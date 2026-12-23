<!DOCTYPE html>
<html lang="ar" dir="rtl">

<head>
    <meta charset="utf-8" />
    <title>تقرير الممولين</title>
    <style>
        body {
            font-family: 'XBRiyaz', sans-serif;
        }

        @page {
            header: page-header;
            footer: page-footer;
        }
    </style>
    <style>
        table.blueTable {
            width: 100%;
            text-align: right;
            border-collapse: collapse;
        }

        table.blueTable td,
        table.blueTable th {
            border: 1px solid #AAAAAA;
            padding: 5px 9px;
            white-space: nowrap;
        }

        table.blueTable tbody td {
            font-size: 13px;
            color: #000000;
        }

        table.blueTable tbody tr:nth-child(even) {
            background: #F5F5F5;
        }

        table.blueTable thead {
            background: #b8b8b8;
            background: -moz-linear-gradient(top, #dedede 0%, #d7d7d7 66%, #D3D3D3 100%);
            background: -webkit-linear-gradient(top, #dedede 0%, #d7d7d7 66%, #D3D3D3 100%);
            background: linear-gradient(to bottom, #dedede 0%, #d7d7d7 66%, #D3D3D3 100%);
            border-bottom: 2px solid #444444;
        }

        table.blueTable thead th {
            font-size: 18px;
            font-weight: bold;
            text-align: right;
        }

        table.blueTable tfoot {
            font-size: 14px;
            font-weight: bold;
            color: #FFFFFF;
            background: #EEEEEE;
            background: -moz-linear-gradient(top, #f2f2f2 0%, #efefef 66%, #EEEEEE 100%);
            background: -webkit-linear-gradient(top, #f2f2f2 0%, #efefef 66%, #EEEEEE 100%);
            background: linear-gradient(to bottom, #f2f2f2 0%, #efefef 66%, #EEEEEE 100%);
            border-top: 2px solid #444444;
        }

        table.blueTable tfoot td {
            font-size: 14px;
        }

        table.blueTable tfoot .links {
            text-align: right;
        }

        table.blueTable tfoot .links a {
            display: inline-block;
            background: #1C6EA4;
            color: #FFFFFF;
            padding: 2px 8px;
            border-radius: 5px;
        }
    </style>
</head>

<body>
    <htmlpageheader name="page-header">
    </htmlpageheader>

    <div lang="ar">
        <table class="blueTable">
            <thead>
                <tr>
                    <td colspan="{{ $showsCosts ? 17 : 15 }}" style="border:0;">
                        <p>
                            <span>مستشفى يافا الطبي</span> /
                            <span>مشروع إجراء عمليات جراحية وتدخلات طبية</span>
                        </p>
                    </td>
                </tr>
                <tr>
                    <td colspan="{{ $showsCosts ? 17 : 15 }}" align="center" style="color: #000;border:0; margin-bottom: 20px;">
                        <h1>تقرير الممولين{{ $archived ? ' (الأرشيف)' : '' }}</h1>
                        @if ($filtered)
                            <span>حسب البحث والفلاتر الحالية</span>
                        @endif
                    </td>
                </tr>
                <tr style="background: #dddddd;">
                    <th>#</th>
                    <th>رقم الممول</th>
                    <th>رقم التخصيص</th>
                    <th>الاسم</th>
                    <th>النوع</th>
                    <th>المرحلة</th>
                    <th>اسم المدير</th>
                    <th>المبلغ ش</th>
                    @if ($showsCosts)
                        <th>التكاليف ش</th>
                        <th>المتبقي ش</th>
                    @endif
                    <th>عدد <br> الحالات</th>
                    <th>الحالات <br> المسجلة</th>
                    <th>الحالات <br> المنفذة</th>
                    @foreach (\App\Models\Financier::FLAGS as $flagLabel)
                        <th style="text-align: center;">{!! str_replace(' ', ' <br> ', e($flagLabel)) !!}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @foreach($financiers as $financier)
                    <tr >
                        <td>{{$loop->iteration}}</td>
                        @php $number = \App\Models\Financier::numberParts($financier->financier_number); @endphp
                        <td>{{ $number['number'] }}</td>
                        <td>{{ $financier->allocationLabel() }}</td>
                        <td style="white-space: normal;">{{$financier->name}}</td>
                        <td>{{ $financier->type_label }}</td>
                        <td>{{$financier->stage}}</td>
                        <td>{{$financier->maneger_name}}</td>
                        <td>{{ is_null($financier->amount_ils) ? '' : number_format($financier->amount_ils, 2) }}</td>
                        @if ($showsCosts)
                            <td>{{ number_format($financier->cost_total, 2) }}</td>
                            <td @if ($financier->remaining < 0) style="color: #b4232a; font-weight: bold;" @endif><span dir="ltr">{{ is_null($financier->remaining) ? '' : number_format($financier->remaining, 2) }}</span></td>
                        @endif
                        <td style="text-align: center;">{{$financier->number_cases}}</td>
                        <td style="text-align: center;">{{ (int) $financier->registered_cases }}</td>
                        <td style="text-align: center;">{{ (int) $financier->done_cases }}</td>
                        @foreach (array_keys(\App\Models\Financier::FLAGS) as $flag)
                            <td style="text-align: center;">
                                @if ($financier->{$flag} == 1)
                                    <p style="font-family: Helvetica, Arial, Sans-Serif; font-size: 16px;">&#9745;</p>
                                @endif
                            </td>
                        @endforeach
                    </tr>
                @endforeach
                <tr style="background: #dddddd; font-weight: bold;">
                    <td colspan="7">المجموع (عدد الممولين: {{ $financiers->count() }})</td>
                    <td>{{ number_format($totals['amount_ils'], 2) }}</td>
                    @if ($showsCosts)
                        <td>{{ number_format($totals['cost_total'], 2) }}</td>
                        <td @if ($totals['remaining'] < 0) style="color: #b4232a;" @endif><span dir="ltr">{{ number_format($totals['remaining'], 2) }}</span></td>
                    @endif
                    <td style="text-align: center;">{{ $totals['number_cases'] }}</td>
                    <td style="text-align: center;">{{ $totals['registered_cases'] }}</td>
                    <td style="text-align: center;">{{ $totals['done_cases'] }}</td>
                    <td colspan="4"></td>
                </tr>
            </tbody>
        </table>
        <htmlpagefooter name="page-footer">
            <table width="100%" style="vertical-align: bottom; color: #000000;  margin: 1em">
                <tr>
                    <td width="33%">{DATE j-m-Y}</td>
                    <td width="33%" align="center">{PAGENO}/{nbpg}</td>
                    @auth
                        <td width="33%" style="text-align: left;">{{ Auth::user()->name }}</td>
                    @else
                        <td width="33%" style="text-align: left;">اسم المستخدم</td>
                    @endauth
                </tr>
            </table>
        </htmlpagefooter>
    </div>


</body>

</html>
