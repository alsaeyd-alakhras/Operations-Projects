{{-- نتيجة فحص الملف ونموذج التأكيد. يُضم من page.blade.php --}}
@php
    $validCount = count($analysis['valid']);
    $errorRows = count($analysis['errors']);
    $errorLines = collect($analysis['errors'])->flatMap(fn (array $problems, int $row) => array_map(fn (array $problem) => ['row' => $row] + $problem, $problems));
    $duplicates = $analysis['duplicates'];
    $fileDuplicates = $analysis['fileDuplicates'];
    $newDoctors = $analysis['newDoctors'];
    $warnings = count($duplicates) + count($fileDuplicates) + count($newDoctors);
    $mode = old('organisation_mode', $organisations->isEmpty() && $mayAddOrganisation ? 'new' : 'existing');
    $errorLimit = 500;
    $duplicateLimit = 100;
    $sampleLimit = 50;
@endphp
<section class="imp-result" aria-labelledby="importResultTitle">
    <h3 class="imp-result__title" id="importResultTitle">نتيجة فحص «{{ $fileName }}»</h3>

    <dl class="imp-stats">
        <div><dt>صفوف الملف</dt><dd id="importTotal">{{ number_format($analysis['total']) }}</dd></div>
        <div class="is-ok"><dt>صحيحة</dt><dd id="importValid">{{ number_format($validCount) }}</dd></div>
        <div @class(['is-bad' => $errorRows])><dt>فيها أخطاء</dt><dd id="importInvalid">{{ number_format($errorRows) }}</dd></div>
        <div @class(['is-warn' => $warnings])><dt>تنبيهات</dt><dd id="importWarnings">{{ number_format($warnings) }}</dd></div>
    </dl>

    @if ($errorRows === 0)
        <div class="imp-banner imp-banner--ok" role="status">
            <i class="fe fe-check-circle"></i>
            <span><strong>تمت معالجة الأسماء كاملة، بقي التأكيد</strong>@if ($warnings) <br>راجع التنبيهات قبل أن تؤكد.@endif</span>
        </div>
    @elseif ($validCount)
        <div class="imp-banner imp-banner--warn" role="status">
            <i class="fe fe-alert-triangle"></i>
            <span>في {{ number_format($errorRows) }} صف أخطاء. صلّح الملف وأعد رفعه، أو استورد الصفوف الصحيحة فقط ({{ number_format($validCount) }}).</span>
        </div>
    @else
        <div class="imp-banner imp-banner--bad" role="alert">
            <i class="fe fe-x-circle"></i>
            <span>كل الصفوف فيها أخطاء، لا شيء يمكن استيراده. صلّح الملف وأعد رفعه.</span>
        </div>
    @endif

    @if ($analysis['notices'])
        <ul class="imp-notices">
            @foreach ($analysis['notices'] as $line)
                <li>{{ $line }}</li>
            @endforeach
        </ul>
    @endif

    @if ($errorRows)
        <section class="imp-card imp-card--flush" id="importErrors">
            <h4 class="imp-card__title"><i class="fe fe-x-circle imp-bad" aria-hidden="true"></i> الأخطاء <small>{{ number_format($errorLines->count()) }}</small></h4>
            <div class="imp-scroll">
                <table class="imp-table">
                    <thead><tr><th>السطر</th><th>الاسم</th><th>العمود</th><th>القيمة في الملف</th><th>السبب</th></tr></thead>
                    <tbody>
                        @foreach ($errorLines->take($errorLimit) as $line)
                            <tr>
                                <td data-label="السطر" class="imp-num">{{ $line['row'] }}</td>
                                <td data-label="الاسم">{{ $line['name'] ?: '—' }}</td>
                                <td data-label="العمود">{{ $line['label'] }}@if ($line['column']) <bdi class="imp-column">{{ $line['column'] }}</bdi>@endif</td>
                                <td data-label="القيمة في الملف"><bdi>{{ $line['value'] !== '' ? $line['value'] : '(فارغ)' }}</bdi></td>
                                <td data-label="السبب" class="imp-reason">{{ $line['message'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if ($errorLines->count() > $errorLimit)
                <p class="imp-more">يظهر أول {{ $errorLimit }} خطأ من {{ number_format($errorLines->count()) }}. صلّحها وأعد الرفع لترى الباقي.</p>
            @endif
        </section>
    @endif

    @if ($duplicates)
        <section class="imp-card" id="importDuplicates">
            <h4 class="imp-card__title"><i class="fe fe-alert-triangle imp-warn" aria-hidden="true"></i> أرقام هوية موجودة في النظام <small>{{ count($duplicates) }}</small></h4>
            <p>للعلم قبل التأكيد، ولا تمنع الاستيراد. إذا لم ترد تكرار حالة، احذف سطرها من الملف وأعد رفعه.</p>
            @foreach (array_slice($duplicates, 0, $duplicateLimit) as $duplicate)
                <div class="imp-duplicate">
                    <p class="imp-duplicate__head">
                        رقم الهوية <bdi><strong>{{ $duplicate['patient_ID'] }}</strong></bdi>
                        @foreach ($duplicate['rows'] as $row)
                            <span class="imp-chip">السطر {{ $row['row'] }}: {{ $row['name'] ?: 'بلا اسم' }}{{ $row['valid'] ? '' : ' (فيه أخطاء)' }}</span>
                        @endforeach
                    </p>
                    @if ($duplicate['records'])
                        <div class="imp-scroll">
                            <table class="imp-table imp-table--sub">
                                <thead>
                                    <tr>
                                        <th>السجل السابق</th>
                                        @foreach (['date' => 'التاريخ', 'operation' => 'العملية', 'doctor' => 'الطبيب', 'branch_name' => 'الفرع'] as $key => $title)
                                            @if (array_key_exists($key, $duplicate['records'][0]))<th>{{ $title }}</th>@endif
                                        @endforeach
                                        <th>الصفحة</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($duplicate['records'] as $record)
                                        <tr>
                                            <td data-label="السجل السابق">{{ $record['name'] }}</td>
                                            @foreach (['date' => 'التاريخ', 'operation' => 'العملية', 'doctor' => 'الطبيب', 'branch_name' => 'الفرع'] as $key => $title)
                                                @if (array_key_exists($key, $record))<td data-label="{{ $title }}">{{ $record[$key] ?: '—' }}</td>@endif
                                            @endforeach
                                            <td data-label="الصفحة">
                                                {{ $record['stage_label'] }}
                                                @if ($record['url'])
                                                    <a class="imp-link" href="{{ $record['url'] }}" target="_blank" rel="noopener">عرض</a>
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                    @if ($duplicate['total'] - $duplicate['hiddenArchived'] > count($duplicate['records']))
                        <p class="imp-more">وسجلات أخرى بنفس الرقم، المجموع {{ $duplicate['total'] }}.</p>
                    @endif
                    @if ($duplicate['hiddenArchived'])
                        <p class="imp-more">{{ $duplicate['hiddenArchived'] }} سجل بنفس الرقم ضمن الحالات المغلقة، وتفاصيله ليست ضمن صلاحياتك.</p>
                    @endif
                </div>
            @endforeach
            @if (count($duplicates) > $duplicateLimit)
                <p class="imp-more">يظهر أول {{ $duplicateLimit }} رقم من {{ count($duplicates) }}.</p>
            @endif
        </section>
    @endif

    @if ($fileDuplicates)
        <section class="imp-card" id="importFileDuplicates">
            <h4 class="imp-card__title"><i class="fe fe-copy imp-warn" aria-hidden="true"></i> أرقام هوية مكررة داخل الملف <small>{{ count($fileDuplicates) }}</small></h4>
            <ul class="imp-list">
                @foreach (array_slice($fileDuplicates, 0, $duplicateLimit) as $group)
                    <li>
                        رقم الهوية <bdi><strong>{{ $group['patient_ID'] }}</strong></bdi>
                        @foreach ($group['rows'] as $row)
                            <span class="imp-chip">السطر {{ $row['row'] }}: {{ $row['name'] ?: 'بلا اسم' }}{{ $row['valid'] ? '' : ' (فيه أخطاء)' }}</span>
                        @endforeach
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    @if ($newDoctors)
        <section class="imp-card" id="importNewDoctors">
            <h4 class="imp-card__title"><i class="fe fe-user-plus imp-warn" aria-hidden="true"></i> أطباء جدد <small>{{ count($newDoctors) }}</small></h4>
            <p>غير موجودين في قائمة الأطباء، ويُضافون إليها عند التأكيد. إذا كان أحدها خطأ كتابة فصلّحه في الملف.</p>
            <ul class="imp-chips">
                @foreach ($newDoctors as $doctor)
                    <li class="imp-chip">{{ $doctor['name'] }} <small>(السطر {{ implode('، ', array_slice($doctor['rows'], 0, 8)) }}{{ count($doctor['rows']) > 8 ? ' …' : '' }})</small></li>
                @endforeach
            </ul>
        </section>
    @endif

    @if ($validCount)
        <details class="imp-card imp-card--flush imp-sample">
            <summary class="imp-card__title">مراجعة الصفوف التي ستُستورد <small>{{ number_format($validCount) }}</small></summary>
            <div class="imp-scroll">
                <table class="imp-table">
                    @php
                        $sampleColumns = array_intersect_key(
                            ['date' => 'التاريخ', 'name' => 'الاسم', 'patient_ID' => 'رقم الهوية', 'phone_number1' => 'جوال 1', 'operation' => 'العملية', 'doctor' => 'الطبيب', 'amount' => 'التكلفة', 'branch_id' => 'الفرع'],
                            reset($analysis['valid'])
                        );
                    @endphp
                    <thead><tr><th>السطر</th>@foreach ($sampleColumns as $title)<th>{{ $title }}</th>@endforeach</tr></thead>
                    <tbody>
                        @foreach (array_slice($analysis['valid'], 0, $sampleLimit, true) as $number => $row)
                            <tr>
                                <td data-label="السطر" class="imp-num">{{ $number }}</td>
                                @foreach ($sampleColumns as $key => $title)
                                    <td data-label="{{ $title }}"><bdi>{{ $key === 'branch_id' ? ($analysis['branchNames'][$row[$key]] ?? '') : $row[$key] }}</bdi></td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if ($validCount > $sampleLimit)
                <p class="imp-more">يظهر أول {{ $sampleLimit }} صف من {{ number_format($validCount) }}.</p>
            @endif
        </details>

        <section class="imp-card imp-confirm" id="importConfirm">
            <h4 class="imp-card__title"><i class="fe fe-home" aria-hidden="true"></i> المؤسسة التي رشحت هذه الحالات</h4>
            <form action="{{ route('records.import.confirm') }}" method="post" id="importConfirmForm">
                @csrf
                <input type="hidden" name="token" value="{{ $token }}">
                <input type="hidden" name="signature" value="{{ $analysis['signature'] }}">
                @if ($errorRows)
                    <input type="hidden" name="only_valid" value="1">
                @endif

                @if ($mayAddOrganisation)
                    <div class="imp-modes" role="radiogroup" aria-label="المؤسسة">
                        <label><input type="radio" name="organisation_mode" value="existing" @checked($mode === 'existing')> مؤسسة موجودة</label>
                        <label><input type="radio" name="organisation_mode" value="new" @checked($mode === 'new')> مؤسسة جديدة</label>
                    </div>
                @else
                    <input type="hidden" name="organisation_mode" value="existing">
                    @php $mode = 'existing'; @endphp
                @endif

                <div class="imp-org" data-mode="existing" @if ($mode !== 'existing') hidden @endif>
                    <label for="financier_number">اختر المؤسسة</label>
                    <select name="financier_number" id="financier_number" class="form-control" @disabled($mode !== 'existing')>
                        <option value="">— اختر —</option>
                        @foreach ($organisations as $organisation)
                            <option value="{{ $organisation['number'] }}" @selected(old('financier_number') === $organisation['number'])>{{ $organisation['label'] }}</option>
                        @endforeach
                    </select>
                    @error('financier_number')<p class="imp-error" role="alert">{{ $message }}</p>@enderror
                </div>

                @if ($mayAddOrganisation)
                    <div class="imp-org imp-org--new" data-mode="new" @if ($mode !== 'new') hidden @endif>
                        <div>
                            <label for="organisation_name">اسم المؤسسة الجديدة</label>
                            <input type="text" name="organisation_name" id="organisation_name" class="form-control" maxlength="200" autocomplete="off" value="{{ old('organisation_name') }}" @disabled($mode !== 'new')>
                            @error('organisation_name')<p class="imp-error" role="alert">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label for="organisation_number">رقم الممول (مقترح ويمكن تعديله)</label>
                            <input type="text" name="organisation_number" id="organisation_number" class="form-control" inputmode="numeric" maxlength="12" autocomplete="off" value="{{ old('organisation_number', $suggestedNumber) }}" @disabled($mode !== 'new')>
                            @error('organisation_number')<p class="imp-error" role="alert">{{ $message }}</p>@enderror
                        </div>
                        @if ($errors->has('organisation_confirmed') || old('organisation_confirmed'))
                            <div class="imp-org__orphan">
                                @error('organisation_confirmed')<p class="imp-error" role="alert">{{ $message }}</p>@enderror
                                <label><input type="checkbox" name="organisation_confirmed" value="1" @checked(old('organisation_confirmed')) @disabled($mode !== 'new')> أؤكد استخدام هذا الرقم</label>
                            </div>
                        @endif
                        <p class="imp-hint">تُنشأ المؤسسة عند التأكيد، وتُستكمل بقية بياناتها لاحقاً من صفحة الممولين.</p>
                    </div>
                @endif

                <div class="imp-actions">
                    <button type="submit" class="rec-btn rec-btn--primary" id="importConfirmButton" data-busy="جارٍ الاستيراد، لا تغلق الصفحة...">
                        <i class="fe fe-check"></i>
                        {{ $errorRows ? 'استيراد الصفوف الصحيحة فقط' : 'تأكيد الاستيراد' }} ({{ number_format($validCount) }})
                    </button>
                    @if ($errorRows)
                        <a class="rec-btn" href="#importUpload"><i class="fe fe-edit-2"></i> سأصلّح الملف وأعيد رفعه</a>
                    @endif
                    <button type="submit" class="rec-btn imp-cancel" form="importCancelForm"><i class="fe fe-x"></i> إلغاء</button>
                </div>
            </form>
        </section>
    @endif

    <form action="{{ route('records.import.confirm') }}" method="post" id="importCancelForm">
        @csrf
        <input type="hidden" name="token" value="{{ $token }}">
        <input type="hidden" name="action" value="cancel">
    </form>
    @unless ($validCount)
        <div class="imp-actions"><button type="submit" class="rec-btn" form="importCancelForm"><i class="fe fe-x"></i> إلغاء هذا الملف</button></div>
    @endunless
</section>
