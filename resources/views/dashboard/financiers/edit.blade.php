<x-front-layout classC="shadow p-3 mb-5 bg-white rounded ">
    <div class="adm-page">
        <div class="adm-head">
            <h2 class="adm-title page-title">تعديل بيانات ممول  : {{$financier->name}}</h2>
        </div>
        <form action="{{route('financiers.update',$financier->id)}}" method="post" enctype="multipart/form-data">
            @csrf
            @method('put')
            @include("dashboard.financiers._form")
        </form>

        {{-- إشعارات الصرف وكشوف التحويل: اختيارية، على الممول نفسه، وتُرفع بعد الصرف (نموذج مستقل خارج نموذج التعديل) --}}
        <section class="rec-section mt-4" id="notices">
            <h6 class="rec-section__title">إشعارات الصرف وكشوف التحويل <small>(اختيارية، للممول كله لا لكل مريض)</small></h6>
            @forelse ($financier->notices()->orderBy('id')->get() as $notice)
                <div class="d-flex align-items-center flex-wrap mb-2" style="gap: 10px">
                    <i class="fe fe-paperclip"></i>
                    <a href="{{ route('financiers.notices.show', [$financier->id, $notice->id]) }}" target="_blank" rel="noopener">{{ $notice->name }}</a>
                    <small class="text-muted">رفعه {{ $notice->uploaded_by_name ?? 'غير معروف' }} — {{ $notice->created_at?->format('Y-m-d H:i') }}</small>
                    <form action="{{ route('financiers.notices.destroy', [$financier->id, $notice->id]) }}" method="post" onsubmit="return confirm('حذف هذا الإشعار؟')">
                        @csrf
                        @method('delete')
                        <button type="submit" class="btn btn-sm p-1 btn-icon text-danger" title="حذف الإشعار" aria-label="حذف الإشعار"><i class="fe fe-trash"></i></button>
                    </form>
                </div>
            @empty
                <p class="fin-note">لا توجد إشعارات مرفوعة.</p>
            @endforelse
            <form action="{{ route('financiers.notices.store', $financier->id) }}" method="post" enctype="multipart/form-data" class="mt-3">
                @csrf
                <input type="file" name="notices[]" id="notice" class="form-control-file" multiple required accept=".{{ implode(',.', \App\Support\UploadedDocument::EXTENSIONS) }}">
                <p class="fin-note">PDF أو صورة أو مستند Word، حتى {{ floor(\App\Support\UploadedDocument::uploadLimit() / 1048576) }} ميجابايت. يمكنك اختيار أكثر من ملف دفعة واحدة (حتى 20)، كل ملف PDF أو صورة أو Word أو ZIP.</p>
                @error('notices')
                    <p class="fin-note fin-note--danger">{{ $message }}</p>
                @enderror
                @error('notices.*')
                    <p class="fin-note fin-note--danger">{{ $message }}</p>
                @enderror
                <button type="submit" class="rec-btn rec-btn--primary"><i class="fe fe-upload"></i> رفع الإشعار</button>
            </form>
        </section>
    </div>
</x-front-layout>
