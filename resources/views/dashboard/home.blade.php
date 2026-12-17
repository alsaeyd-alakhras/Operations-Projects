<x-front-layout>
    @push('styles')
        <link rel="stylesheet" href="{{ \App\Support\PublicAsset::url('css/records.css') }}">
        <link rel="stylesheet" href="{{ \App\Support\PublicAsset::url('css/home.css') }}">
    @endpush
    <div class="home-page {{ $statistics ? 'home-page--stats' : '' }}">
        <div class="home-wrap">
            @if ($canYafa || $canKuwaiti)
                <h2 class="home-title">أهلاً {{ auth()->user()->name }}</h2>
                <p class="home-sub">اختر القسم الذي تريد المتابعة فيه</p>
                <div class="home-grid">
                    @if ($canYafa)
                    <a class="home-card" href="{{ \App\Services\RecordLanding::url(auth()->user()) }}">
                        <span class="home-card__icon"><i class="fe fe-layers"></i></span>
                        <h3 class="home-card__title">مستشفى يافا — سجلات العمليات</h3>
                        <p class="home-card__desc">متابعة سجلات المرضى والعمليات والموافقات</p>
                        @if (!is_null($yafaCount))
                            <span class="home-card__chip">السجلات الحالية<b>{{ number_format($yafaCount) }}</b></span>
                        @endif
                    </a>
                    @endif
                    @if ($canKuwaiti)
                    <a class="home-card" href="{{ route('kuwaiti-cases.index') }}">
                        <span class="home-card__icon"><i class="fe fe-activity"></i></span>
                        <h3 class="home-card__title">المركز الكويتي — حالات CT</h3>
                        <p class="home-card__desc">متابعة حالات التصوير المقطعي والبحث الاجتماعي</p>
                        @if ($kuwaitiChip)
                            <span class="home-card__chip">{{ $kuwaitiChip['label'] }}<b>{{ number_format($kuwaitiChip['count']) }}</b></span>
                        @endif
                    </a>
                    @endif
                </div>
            @else
                <div class="home-empty">
                    <h3 class="home-title">لا توجد صلاحيات بعد</h3>
                    <p class="mb-0">حسابك غير مرتبط بأي قسم حالياً، يرجى التواصل مع الإدارة لتفعيل الصلاحيات.</p>
                </div>
            @endif

            @if ($statistics)
                @php
                    $sections = $statistics['sections'];
                    $stages = \App\Models\Record::STAGES;
                    if (! $statistics['includesArchive']) {
                        unset($stages[\App\Models\Record::STAGE_ARCHIVED]);
                    }
                    // المفتاح => [العنوان، توضيح، بعرض الصفحة؟]
                    $cards = array_filter([
                        'monthly' => ['الحركة الشهرية', 'عدد الحالات حسب شهر تاريخ السجل.', true],
                        'branches' => ['حسب الفرع', 'كل فرع موزعاً على الصفحات.', true],
                        'sources' => ['حسب جهة الترشيح', null, false],
                        'organisations' => ['حسب المؤسسة', 'الحالات التي جهة ترشيحها «مؤسسة».', false],
                        'doctors' => ['حسب الطبيب', 'صيغ الاسم المدمجة تُجمع هنا فقط، والسجلات لا تتغير.', false],
                        'operations' => ['حسب العملية', 'تُجمع الكتابات المتقاربة (أ/ا، ة/ه، ى/ي).', false],
                        'consent' => ['ملف الإقرار', null, true],
                        'money' => ['المبالغ', 'مجموع القيم المالية لكل صفحة.', true],
                    ], fn ($key) => $sections[$key], ARRAY_FILTER_USE_KEY);
                    $chartCards = ['monthly', 'branches', 'sources', 'organisations', 'doctors', 'operations'];
                    $config = ['url' => route('dashboard.statistics'), 'stages' => $stages];
                @endphp
                <section class="st" id="statistics" aria-labelledby="stTitle">
                    <header class="st-head">
                        <h2 class="st-title" id="stTitle">إحصائيات يافا</h2>
                        <p class="st-note">{{ $statistics['includesArchive'] ? 'تشمل كل الصفحات بما فيها الحالات المغلقة.' : 'لا تشمل الحالات المغلقة (تحتاج صلاحية عرضها).' }}</p>
                    </header>

                    <form class="st-filters" id="stFilters" autocomplete="off">
                        <label class="st-field">
                            <span>السنة</span>
                            <select name="year" class="form-control">
                                <option value="all">كل السنوات</option>
                                @foreach ($statistics['years'] as $year)
                                    <option value="{{ $year }}">{{ $year }}</option>
                                @endforeach
                            </select>
                        </label>
                        @if ($sections['period'])
                            <label class="st-field">
                                <span>من تاريخ</span>
                                <input type="date" name="from_date" class="form-control">
                            </label>
                            <label class="st-field">
                                <span>إلى تاريخ</span>
                                <input type="date" name="to_date" class="form-control">
                            </label>
                        @endif
                        @if ($sections['new_only'])
                            <fieldset class="st-switch" aria-describedby="stNewHint">
                                <legend class="sr-only">نطاق السجلات</legend>
                                <label><input type="radio" name="new_only" value="0" checked><span>الكل</span></label>
                                <label><input type="radio" name="new_only" value="1"><span>الجديد فقط</span></label>
                            </fieldset>
                        @endif
                        <button type="reset" class="st-button">إعادة ضبط</button>
                    </form>
                    @if ($sections['new_only'])
                        <p class="st-note" id="stNewHint">«الجديد فقط»: السجلات التي لها جهة ترشيح، دون السجلات القديمة.</p>
                    @endif

                    <div class="st-error" id="stError" role="alert" hidden>
                        <span></span>
                        <button type="button" class="st-button" id="stRetry">إعادة المحاولة</button>
                    </div>

                    <div class="st-body" id="stBody" aria-busy="true">
                        <ul class="st-tiles" aria-label="عدد الحالات في كل صفحة">
                            <li class="st-tile st-tile--total">
                                <span class="st-tile__label">الإجمالي</span>
                                <b class="st-tile__value" data-total>…</b>
                            </li>
                            @foreach ($stages as $key => $label)
                                <li>
                                    <a class="st-tile" href="{{ route(\App\Models\Record::STAGE_ROUTES[$key]) }}">
                                        <span class="st-tile__label"><i class="st-dot st-dot--{{ $key }}"></i>{{ $label }}</span>
                                        <b class="st-tile__value" data-stage="{{ $key }}">…</b>
                                    </a>
                                </li>
                            @endforeach
                        </ul>

                        @if ($sections['waiting_office'] || $sections['waiting_management'])
                            <h3 class="st-subtitle">أين تقف الحالات المفتوحة</h3>
                            <ul class="st-tiles st-tiles--pending">
                                @if ($sections['waiting_office'])
                                    <li class="st-tile">
                                        <span class="st-tile__label">بانتظار المكتب</span>
                                        <b class="st-tile__value" data-pending="office">…</b>
                                        <span class="st-tile__hint">في «جديد» ولها فرع لم يرد</span>
                                    </li>
                                @endif
                                @if ($sections['waiting_management'])
                                    <li class="st-tile">
                                        <span class="st-tile__label">بانتظار الإدارة</span>
                                        <b class="st-tile__value" data-pending="management">…</b>
                                        <span class="st-tile__hint">في «الترشيح» بلا قرار إدارة</span>
                                    </li>
                                    <li class="st-tile">
                                        <span class="st-tile__label">موافق بانتظار التنفيذ</span>
                                        <b class="st-tile__value" data-pending="approved">…</b>
                                        <span class="st-tile__hint">في «الترشيح» وعليها موافقة</span>
                                    </li>
                                @endif
                            </ul>
                            @if ($sections['branches'])
                                <p class="st-note" data-no-branch hidden>وفي «جديد» أيضاً <b></b> حالة بلا فرع، لا تنتظر رد مكتب.</p>
                            @endif
                        @endif

                        <div class="st-grid">
                            @foreach ($cards as $key => [$title, $hint, $wide])
                                <article class="st-card {{ $wide ? 'st-card--wide' : '' }}" data-card="{{ $key }}" aria-labelledby="stCard-{{ $key }}">
                                    <h3 class="st-card__title" id="stCard-{{ $key }}">{{ $title }}</h3>
                                    @if ($hint)
                                        <p class="st-note">{{ $hint }}</p>
                                    @endif
                                    <p class="st-note st-card__summary" data-summary hidden></p>
                                    <p class="st-empty" data-empty hidden>لا توجد بيانات ضمن هذا الفلتر.</p>
                                    @if (in_array($key, $chartCards, true))
                                        <div class="st-scroll" dir="ltr"><div class="st-chart" data-chart></div></div>
                                        <details class="st-details">
                                            <summary>عرض الجدول</summary>
                                            <div class="st-table" data-table></div>
                                        </details>
                                    @else
                                        <div data-content></div>
                                    @endif
                                </article>
                            @endforeach
                        </div>
                    </div>
                </section>
            @endif
        </div>
    </div>
    @push('scripts')
        <script>
            try { document.documentElement.classList.toggle('rec-dark', localStorage.getItem('mode') === 'dark'); } catch (e) {}
        </script>
        @if ($statistics)
            <script>window.homeStatistics = @json($config);</script>
            <script src="{{ \App\Support\PublicAsset::url('js/home-statistics.js') }}"></script>
        @endif
    @endpush
</x-front-layout>
