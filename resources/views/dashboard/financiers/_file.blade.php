{{-- حقل رفع ملف: $name، $id، $current (['url','name','meta'] أو null)، $multiple، $required --}}
@php
    $multiple = $multiple ?? false;
    $required = $required ?? false;
    $limit = floor(\App\Support\UploadedDocument::uploadLimit() / 1048576);
@endphp
@if (! empty($current))
    <div class="fin-current">
        <i class="fe fe-paperclip"></i>
        <a href="{{ $current['url'] }}" target="_blank" rel="noopener">{{ $current['name'] }}</a>
        @if (! empty($current['meta']))
            <small>{{ $current['meta'] }}</small>
        @endif
        <small class="fin-current__hint">رفع ملف جديد يستبدله</small>
    </div>
@endif
<label class="fin-file" for="{{ $id }}">
    <input type="file" name="{{ $name }}{{ $multiple ? '[]' : '' }}" id="{{ $id }}" class="fin-file__input" @if ($multiple) multiple @endif @if ($required) required @endif accept=".{{ implode(',.', \App\Support\UploadedDocument::EXTENSIONS) }}">
    <i class="fe fe-upload-cloud fin-file__icon"></i>
    <span class="fin-file__text">
        <strong data-empty="{{ $multiple ? 'اسحب الملفات هنا أو اضغط للاختيار' : 'اسحب الملف هنا أو اضغط للاختيار' }}">{{ $multiple ? 'اسحب الملفات هنا أو اضغط للاختيار' : 'اسحب الملف هنا أو اضغط للاختيار' }}</strong>
        <small>PDF أو صورة أو Word أو ZIP، حتى {{ $limit }} ميجابايت{{ $multiple ? ' للملف، وحتى 20 ملفاً' : '' }}</small>
    </span>
</label>
@error($name)
    <p class="fin-note fin-note--danger">{{ $message }}</p>
@enderror
@error($name.'.*')
    <p class="fin-note fin-note--danger">{{ $message }}</p>
@enderror
