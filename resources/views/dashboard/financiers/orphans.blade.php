{{-- أرقام ممولين موجودة في السجلات وليست في جدول الممولين (خطة 2.7). الإضافة تنشئ ممولاً فقط. --}}
<x-front-layout>
    @push('styles')
        <link rel="stylesheet" href="{{ \App\Support\PublicAsset::url('css/records.css') }}">
        <link rel="stylesheet" href="{{ \App\Support\PublicAsset::url('css/admin-pages.css') }}">
        <link rel="stylesheet" href="{{ \App\Support\PublicAsset::url('css/financiers.css') }}">
        <script>
            try { document.documentElement.classList.toggle('rec-dark', localStorage.getItem('mode') === 'dark'); } catch (e) {}
        </script>
    @endpush
    <div class="adm-page fin-orphans">
        @include('dashboard.financiers._tabs', ['tab' => 'orphans'])
        <div class="adm-head">
            <div>
                <h2 class="adm-title page-title">أرقام في السجلات بدون ممول</h2>
                <p class="adm-sub">إضافة الممول تربطه بحالات رقمه دون أي تعديل على السجلات، وتُستكمل بياناته لاحقاً.</p>
            </div>
            <div class="adm-actions">
                <input type="search" id="fin-orphan-search" class="form-control fin-orphan-search" placeholder="ابحث برقم الممول..." aria-label="ابحث برقم الممول" autocomplete="off" inputmode="numeric">
            </div>
        </div>

        <div class="adm-card">
            <div class="fin-orphan-scroll">
                <table class="table adm-table" id="fin-orphan-table">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>رقم الممول</th>
                            <th>الحالات المسجلة</th>
                            <th>الحالات المنفذة</th>
                            <th>أول حالة</th>
                            <th>آخر حالة</th>
                            @can('create', 'App\\Models\Financier')
                                <th class="adm-flag-cell">إضافة</th>
                            @endcan
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($orphans as $orphan)
                            <tr data-number="{{ $orphan->financier_number }}" data-registered="{{ (int) $orphan->registered }}" data-done="{{ (int) $orphan->done_count }}">
                                <td class="adm-idx">{{ $loop->iteration }}</td>
                                <td class="adm-name">{{ \App\Models\Financier::displayNumber($orphan->financier_number) }}</td>
                                <td class="adm-num">{{ number_format($orphan->registered) }}</td>
                                <td class="adm-num">{{ number_format($orphan->done_count) }}</td>
                                <td>{{ $orphan->first_date ? substr($orphan->first_date, 0, 10) : '' }}</td>
                                <td>{{ $orphan->last_date ? substr($orphan->last_date, 0, 10) : '' }}</td>
                                @can('create', 'App\\Models\Financier')
                                    <td class="adm-act">
                                        <button type="button" class="rec-btn fin-orphan-add" data-number="{{ $orphan->financier_number }}" data-registered="{{ (int) $orphan->registered }}">
                                            <i class="fe fe-plus"></i> إضافة ممول
                                        </button>
                                    </td>
                                @endcan
                            </tr>
                        @empty
                            <tr>
                                <td colspan="7" class="adm-empty">كل أرقام الممولين في السجلات لها ممول</td>
                            </tr>
                        @endforelse
                        <tr id="fin-orphan-none" hidden>
                            <td colspan="7" class="adm-empty">لا يوجد رقم مطابق</td>
                        </tr>
                    </tbody>
                    @if ($orphans->isNotEmpty())
                        <tfoot>
                            <tr>
                                <td id="fin-orphan-count">{{ number_format($orphans->count()) }}</td>
                                <td>المجموع</td>
                                <td class="adm-num" id="fin-orphan-registered">{{ number_format($orphans->sum('registered')) }}</td>
                                <td class="adm-num" id="fin-orphan-done">{{ number_format($orphans->sum('done_count')) }}</td>
                                <td colspan="3"></td>
                            </tr>
                        </tfoot>
                    @endif
                </table>
            </div>
        </div>

        @can('create', 'App\\Models\Financier')
            <div class="modal fade rec-modal fin-modal" id="fin-orphan-modal" tabindex="-1" role="dialog" aria-labelledby="fin-orphan-title" aria-hidden="true" @if ($errors->any()) data-open="1" @endif>
                <div class="modal-dialog modal-dialog-centered" role="document">
                    <div class="modal-content">
                        <div class="modal-header">
                            <h5 class="modal-title" id="fin-orphan-title">إضافة ممول</h5>
                            <button type="button" class="close" data-dismiss="modal" aria-label="إغلاق"><span aria-hidden="true">&times;</span></button>
                        </div>
                        <form action="{{ route('financiers.orphans.store') }}" method="post" class="rec-form">
                            @csrf
                            <div class="modal-body">
                                @if ($errors->any())
                                    <div class="alert alert-danger" role="alert">
                                        @foreach ($errors->all() as $error)
                                            <div>{{ $error }}</div>
                                        @endforeach
                                    </div>
                                @endif
                                <div class="form-group">
                                    <label for="orphan_number">رقم الممول</label>
                                    <input type="text" class="form-control" id="orphan_number" name="financier_number" value="{{ old('financier_number') }}" readonly required>
                                </div>
                                <div class="form-group mb-0">
                                    <label for="orphan_name">اسم الممول</label>
                                    <input type="text" class="form-control" id="orphan_name" name="name" value="{{ old('name') }}" maxlength="255" required>
                                </div>
                                <p class="fin-note" id="fin-orphan-note"></p>
                            </div>
                            <div class="modal-footer">
                                <button type="button" class="rec-btn" data-dismiss="modal">إلغاء</button>
                                <button type="submit" class="rec-btn rec-btn--primary"><i class="fe fe-check"></i> إضافة الممول</button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        @endcan
    </div>

    @push('scripts')
        <script src="{{ \App\Support\PublicAsset::url('js/financiers/orphans.js') }}"></script>
    @endpush
</x-front-layout>
