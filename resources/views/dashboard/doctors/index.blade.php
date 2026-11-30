<x-front-layout classC="shadow p-3 mb-5 bg-white rounded ">
    @push('styles')
        <link rel="stylesheet" href="{{ \App\Support\PublicAsset::url('css/records.css') }}">
        <link rel="stylesheet" href="{{ \App\Support\PublicAsset::url('css/admin-pages.css') }}">
        <link rel="stylesheet" href="{{ \App\Support\PublicAsset::url('css/doctors.css') }}">
        <script>
            try { document.documentElement.classList.toggle('rec-dark', localStorage.getItem('mode') === 'dark'); } catch (e) {}
        </script>
    @endpush
    @php
        $canCreate = auth()->user()->can('create', \App\Models\Doctor::class);
        $canUpdate = auth()->user()->can('update', \App\Models\Doctor::class);
        $canDelete = auth()->user()->can('delete', \App\Models\Doctor::class);
        $canMerge = $canUpdate && $doctors->count() > 1;
        $mergeFailed = $errors->has('source_id') || $errors->has('target_id');
    @endphp
    <div class="adm-page doc-page">
        <div class="adm-head">
            <div>
                <h2 class="adm-title page-title">أطباء يافا <small>{{ $doctors->count() }}</small></h2>
                <p class="adm-sub">تعديل الأسماء ودمجها وحذفها يخص هذه القائمة والإحصائيات فقط، ولا يغير الاسم المكتوب في أي سجل.</p>
            </div>
            <div class="adm-actions">
                @if ($canCreate)
                    <a class="rec-btn rec-btn--primary" href="{{ route('doctors.create') }}">
                        <i class="fe fe-plus"></i> إضافة طبيب
                    </a>
                @endif
            </div>
        </div>

        @if ($mergeFailed)
            <div class="doc-alert" role="alert">
                {{ $errors->first('source_id') ?: $errors->first('target_id') }}
            </div>
        @endif

        <div class="adm-card">
            <div class="doc-search">
                <i class="fe fe-search" aria-hidden="true"></i>
                <input type="search" id="doctorSearch" class="doc-search__input" autocomplete="off"
                    placeholder="ابحث باسم الطبيب أو بإحدى صيغه" aria-label="بحث في الأطباء">
                <span class="doc-search__count" id="doctorSearchCount" aria-live="polite"></span>
            </div>
            <div class="adm-scroll">
                <table class="table adm-table doc-table">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>اسم الطبيب</th>
                            <th>الصيغ المدمجة</th>
                            <th>عدد الاستخدام</th>
                            @if ($canUpdate || $canDelete)
                                <th class="adm-flag-cell">الحدث</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($doctors as $doctor)
                            @php $count = $usage[$doctor->id] ?? 0; @endphp
                            <tr class="doc-row" data-id="{{ $doctor->id }}" data-name="{{ $doctor->name }}"
                                data-search="{{ implode('|', array_map([\App\Models\Doctor::class, 'normalize'], $doctor->variants())) }}">
                                <td class="adm-idx">{{ $loop->iteration }}</td>
                                <td class="adm-name">{{ $doctor->name }}</td>
                                <td class="doc-aliases">
                                    @forelse ($doctor->aliases ?? [] as $alias)
                                        <span class="doc-chip">{{ $alias }}</span>
                                    @empty
                                        <span class="doc-none">لا يوجد</span>
                                    @endforelse
                                </td>
                                <td class="adm-num doc-count" data-label="عدد الاستخدام">{{ number_format($count) }}</td>
                                @if ($canUpdate || $canDelete)
                                    <td class="adm-act">
                                        <div class="doc-actions">
                                            @if ($canUpdate)
                                                <a class="doc-act" href="{{ route('doctors.edit', $doctor->id) }}" title="تعديل" aria-label="تعديل {{ $doctor->name }}">
                                                    <i class="fe fe-edit"></i> <span>تعديل</span>
                                                </a>
                                            @endif
                                            @if ($canMerge)
                                                <button type="button" class="doc-act doc-merge-btn" title="دمج في طبيب آخر" aria-label="دمج {{ $doctor->name }} في طبيب آخر">
                                                    <i class="fe fe-git-merge"></i> <span>دمج</span>
                                                </button>
                                            @endif
                                            @if ($canDelete)
                                                <form action="{{ route('doctors.destroy', $doctor->id) }}" method="post" class="doc-delete-form"
                                                    data-confirm="حذف «{{ $doctor->name }}» من قائمة الأطباء؟{{ $count ? ' الاسم مستخدم في '.$count.' سجل، ولن تتغير هذه السجلات.' : '' }}">
                                                    @csrf
                                                    @method('delete')
                                                    <button type="submit" class="doc-act doc-act--danger" title="حذف" aria-label="حذف {{ $doctor->name }}">
                                                        <i class="fe fe-trash-2"></i> <span>حذف</span>
                                                    </button>
                                                </form>
                                            @endif
                                        </div>
                                    </td>
                                @endif
                            </tr>
                        @endforeach
                        <tr class="doc-empty" @if ($doctors->isNotEmpty()) hidden @endif>
                            <td colspan="{{ $canUpdate || $canDelete ? 5 : 4 }}" class="adm-empty">
                                {{ $doctors->isEmpty() ? 'لا يوجد أطباء بعد' : 'لا يوجد طبيب مطابق للبحث' }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    @if ($canMerge)
        <div class="modal fade rec-modal" id="mergeDoctor" tabindex="-1" role="dialog" aria-labelledby="mergeDoctorTitle" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered" role="document">
                <div class="modal-content doc-modal">
                    <form action="{{ route('doctors.merge') }}" method="post" class="rec-form">
                        @csrf
                        <input type="hidden" name="source_id" id="mergeSource">
                        <div class="rec-form__head">
                            <h5 class="rec-form__title" id="mergeDoctorTitle">دمج طبيب</h5>
                            <button type="button" class="rec-form__x" data-dismiss="modal" aria-label="إغلاق"><i class="fe fe-x"></i></button>
                        </div>
                        <div class="rec-form__body">
                            <p class="doc-modal__text">
                                سيُدمج <strong class="merge-source-name"></strong> في الطبيب الذي تختاره: يصير اسمه وصيغه صيغاً له،
                                ويُحذف من القائمة. السجلات لا تتغير، ولا يمكن التراجع عن الدمج بزر واحد.
                            </p>
                            <div class="form-group">
                                <label for="mergeTarget">الدمج في</label>
                                <select name="target_id" id="mergeTarget" class="form-control" required>
                                    <option value="">اختر الطبيب</option>
                                    @foreach ($doctors as $doctor)
                                        <option value="{{ $doctor->id }}">{{ $doctor->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>
                        <div class="rec-form__foot">
                            <button type="button" class="rec-btn" data-dismiss="modal"><i class="fe fe-x"></i> إلغاء</button>
                            <button type="submit" class="rec-btn rec-btn--primary" id="mergeSubmit" disabled><i class="fe fe-git-merge"></i> تأكيد الدمج</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    @endif

    @push('scripts')
        <script src="{{ \App\Support\PublicAsset::url('js/doctors/index.js') }}"></script>
    @endpush
</x-front-layout>
