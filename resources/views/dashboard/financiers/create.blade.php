<x-front-layout classC="shadow p-3 mb-5 bg-white rounded ">
    <div class="adm-page">
        <div class="adm-head">
            <h2 class="adm-title page-title">إضافة حساب ممول جديد</h2>
        </div>
        <form action="{{route('financiers.store')}}" method="post" enctype="multipart/form-data">
            @csrf
            @include("dashboard.financiers._form")
        </form>
    </div>
</x-front-layout>
