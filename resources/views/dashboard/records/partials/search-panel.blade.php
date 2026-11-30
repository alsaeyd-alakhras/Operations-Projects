{{--
    فوق الجدول (خطة 2.2): شريط «عرض حالة واحدة» (?focus=ID) وقائمة «موجود في صفحات أخرى».
    الزر رابط عادي لنفس الصفحة بلا focus، والباقي تملؤه js/records/search.js.
--}}
<div id="rec-focus-bar" class="rec-focus" @unless (request()->filled('focus')) hidden @endunless>
    <i class="fe fe-eye" aria-hidden="true"></i>
    <p class="rec-focus__text" role="status">تعرض الآن حالة واحدة فقط.</p>
    <a class="rec-focus__go" hidden></a>
    <a class="rec-focus__cancel" href="{{ route(\App\Models\Record::STAGE_ROUTES[$stage]) }}"><i class="fe fe-x" aria-hidden="true"></i> إلغاء العرض</a>
</div>
<section id="rec-search-panel" class="rec-found" aria-label="موجود في صفحات أخرى" hidden></section>
<p id="rec-search-status" class="sr-only" role="status"></p>
