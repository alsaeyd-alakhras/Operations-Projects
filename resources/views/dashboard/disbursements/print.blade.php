<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8" />
    <title>كشف صرف رقم {{ $disbursement->id }}</title>
    <style>
        body { font-family: 'XBRiyaz', sans-serif; }
        @page { footer: page-footer; }
        table.sheet { width: 100%; border-collapse: collapse; text-align: right; margin-bottom: 14px; }
        table.sheet th, table.sheet td { border: 1px solid #aaa; padding: 5px 8px; font-size: 12px; }
        table.sheet th { background: #ddd; }
    </style>
</head>
<body>
    <div lang="ar">
        <p>مستشفى يافا الطبي / مشروع إجراء عمليات جراحية وتدخلات طبية</p>
        <h2 style="text-align: center;">كشف صرف الأطباء - دفعة رقم {{ $disbursement->id }}</h2>
        <p>
            تاريخ الصرف: {{ $disbursement->paid_on->format('Y-m-d') }} -
            عدد الحالات: {{ number_format($disbursement->cases_count) }} -
            المجموع: {{ number_format($disbursement->total) }}
            @if ($disbursement->notes)<br>ملاحظة: {{ $disbursement->notes }}@endif
        </p>
        <table class="sheet">
            <thead>
                <tr><th colspan="3">ملخص حسب الطبيب</th></tr>
                <tr><th>الطبيب</th><th>عدد الحالات</th><th>المبلغ</th></tr>
            </thead>
            <tbody>
                @foreach ($summary as $line)
                    <tr><td>{{ $line['doctor'] }}</td><td>{{ number_format($line['count']) }}</td><td>{{ number_format($line['total']) }}</td></tr>
                @endforeach
                <tr><th>المجموع</th><th>{{ number_format($summary->sum('count')) }}</th><th>{{ number_format($summary->sum('total')) }}</th></tr>
            </tbody>
        </table>
        @foreach ($groups as $doctor => $rows)
            <table class="sheet">
                <thead>
                    <tr><th colspan="6">الطبيب: {{ $doctor }}</th></tr>
                    <tr><th>#</th><th>المريض</th><th>الهوية</th><th>العملية</th><th>التاريخ</th><th>المبلغ</th></tr>
                </thead>
                <tbody>
                    @foreach ($rows as $row)
                        <tr>
                            <td>{{ $loop->iteration }}</td>
                            <td>{{ $row['name'] }}</td>
                            <td>{{ $row['patient_ID'] }}</td>
                            <td>{{ $row['operation'] }}</td>
                            <td>{{ substr((string) $row['date'], 0, 10) }}</td>
                            <td>{{ number_format((int) $row['paid_amount']) }}</td>
                        </tr>
                    @endforeach
                    <tr><th colspan="5">مجموع الطبيب ({{ number_format($rows->count()) }} حالة)</th><th>{{ number_format($rows->sum('paid_amount')) }}</th></tr>
                </tbody>
            </table>
        @endforeach
        <p>توقيع المحاسب: ........................ &nbsp;&nbsp;&nbsp; توقيع المستلم: ........................</p>
    </div>
    <htmlpagefooter name="page-footer">
        <table width="100%">
            <tr>
                <td width="33%">{DATE j-m-Y}</td>
                <td width="33%" align="center">{PAGENO}/{nbpg}</td>
                <td width="33%" style="text-align: left;">{{ $disbursement->user_name }}</td>
            </tr>
        </table>
    </htmlpagefooter>
</body>
</html>
