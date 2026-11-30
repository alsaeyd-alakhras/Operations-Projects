{{--
    صفحة استيراد الحالات من Excel (خطة 2.6). المتحكم: RecordImportController@page.
    $analysis = null قبل رفع ملف، وإلا ناتج ImportAnalyzer. $refusal سبب منع المستخدم من الاستيراد.
--}}
<x-front-layout title="استيراد الحالات">
    @push('styles')
        <link rel="stylesheet" href="{{ \App\Support\PublicAsset::url('css/records.css') }}">
        <link rel="stylesheet" href="{{ \App\Support\PublicAsset::url('css/admin-pages.css') }}">
        <link rel="stylesheet" href="{{ \App\Support\PublicAsset::url('css/records-import.css') }}">
        <script>
            try { document.documentElement.classList.toggle('rec-dark', localStorage.getItem('mode') === 'dark'); } catch (e) {}
        </script>
    @endpush
    @php $result = session('import_result'); @endphp
    <div class="adm-page imp-page">
        <div class="adm-head">
            <div>
                <h2 class="adm-title page-title">استيراد الحالات من Excel</h2>
                <p class="adm-sub">لا يُحفظ شيء قبل أن تؤكد. الحالات المستوردة تدخل صفحة «جديد» بفروعها، وجهة ترشيحها المؤسسة التي تختارها.</p>
            </div>
            <div class="adm-actions">
                @can('view', \App\Models\Record::class)
                    <a class="rec-btn" href="{{ route('records.index') }}"><i class="fe fe-arrow-right"></i> صفحة «جديد»</a>
                @endcan
            </div>
        </div>

        @if (session('import_error'))
            <div class="imp-banner imp-banner--bad" role="alert"><i class="fe fe-x-circle"></i> <span>{{ session('import_error') }}</span></div>
        @endif
        @if (session('import_info'))
            <div class="imp-banner" role="status"><i class="fe fe-info"></i> <span>{{ session('import_info') }}</span></div>
        @endif
        @if ($notice)
            <div class="imp-banner imp-banner--warn" role="status"><i class="fe fe-alert-triangle"></i> <span>{{ $notice }}</span></div>
        @endif

        @if ($result)
            <section class="imp-card imp-done" role="status">
                <i class="fe fe-check-circle" aria-hidden="true"></i>
                <div>
                    <h3 class="imp-done__title">تم استيراد {{ number_format($result['count']) }} حالة</h3>
                    <p>
                        المؤسسة: <strong>{{ $result['organisation'] }}</strong> (رقم الممول {{ $result['number'] }}){{ $result['newOrganisation'] ? '، أُضيفت جديدة وتُستكمل بياناتها من صفحة الممولين' : '' }}.
                        @if ($result['newDoctors']) أُضيف {{ $result['newDoctors'] }} طبيب إلى قائمة الأطباء. @endif
                        @if ($result['skipped']) لم يُستورد {{ number_format($result['skipped']) }} صف فيه أخطاء: صلّحها وارفعها وحدها حتى لا تتكرر البقية. @endif
                    </p>
                    @can('view', \App\Models\Record::class)
                        <a class="rec-btn rec-btn--primary" href="{{ route('records.index') }}">عرض صفحة «جديد»</a>
                    @endcan
                </div>
            </section>
        @endif

        @if ($refusal)
            <div class="imp-banner imp-banner--bad" role="alert"><i class="fe fe-lock"></i> <span>{{ $refusal }}</span></div>
        @else
            @if ($analysis)
                @include('dashboard.records.import.result')
            @endif

            <div class="imp-steps">
                <section class="imp-card">
                    <h3 class="imp-card__title"><i class="fe fe-download" aria-hidden="true"></i> نموذج الاستيراد</h3>
                    <p>يتولد الآن من النظام بقوائم الفروع والأطباء الحالية. الأعمدة الحمراء المعلّمة بنجمة إجبارية.</p>
                    <ul class="imp-tips">
                        <li>اكتب البيانات في ورقة «البيانات»، صفاً لكل حالة، حتى {{ number_format($maxRows) }} صف.</li>
                        <li>اختر الفرع وبقية الخيارات من القوائم المنسدلة. الطبيب غير الموجود اكتب اسمه.</li>
                        <li>لا تكتب المؤسسة في الملف، تختارها عند التأكيد.</li>
                    </ul>
                    <a class="rec-btn" id="importTemplate" href="{{ route('records.import.template') }}"><i class="fe fe-file-text"></i> تنزيل النموذج</a>
                </section>

                <section class="imp-card" id="importUpload">
                    <h3 class="imp-card__title"><i class="fe fe-upload" aria-hidden="true"></i> {{ ! $analysis ? 'رفع الملف وفحصه' : ($analysis['errors'] ? 'رفع الملف بعد تصليحه' : 'رفع ملف آخر') }}</h3>
                    <p>ملف xlsx حتى {{ $maxFileKb / 1024 }} ميغابايت. الرفع يفحص الصفوف فقط ولا يحفظها.</p>
                    <form action="{{ route('records.import.preview') }}" method="post" enctype="multipart/form-data" id="importUploadForm" data-max-kb="{{ $maxFileKb }}">
                        @csrf
                        <label class="imp-file" for="importFile">
                            <input type="file" name="file" id="importFile" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required aria-describedby="importFileError">
                        </label>
                        <p class="imp-error" id="importFileError" role="alert" @unless ($errors->has('file')) hidden @endunless>{{ $errors->first('file') }}</p>
                        <button type="submit" class="rec-btn rec-btn--primary" data-busy="جارٍ الفحص..."><i class="fe fe-search"></i> فحص الملف</button>
                    </form>
                </section>
            </div>
        @endif
    </div>

    @push('scripts')
        <script src="{{ \App\Support\PublicAsset::url('js/records/import.js') }}"></script>
    @endpush
</x-front-layout>
