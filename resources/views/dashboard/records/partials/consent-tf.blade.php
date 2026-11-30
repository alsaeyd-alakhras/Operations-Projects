{{-- خلية ذيل عمود «الإقرار»، بنفس شرط consent-th. --}}
@if (\App\Models\Record::userCanViewConsent(auth()->user()))
<td></td>
@endif
