{{-- خلية رأس عمود «الإقرار» (بعد جهة الترشيح). نفس شرط العمود في consent.js (config.consent.canView). --}}
@if (\App\Models\Record::userCanViewConsent(auth()->user()))
<th class="text-white text-center" data-label="الإقرار">الإقرار</th>
@endif
