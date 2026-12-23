{{-- إعدادات (RecordsPage.config.payout) وسكربت الصرف. لا يُحمّل للفروع. --}}
@php
    $payoutMayDisburse = \App\Services\DisbursementService::userMayDisburse(auth()->user());
    $payoutConfig = [
        'canDisburse' => $payoutMayDisburse,
        'countsUrl' => route('disbursements.counts'),
        'previewUrl' => $payoutMayDisburse ? route('disbursements.preview') : null,
        'selectableUrl' => $payoutMayDisburse ? route('disbursements.selectable') : null,
        'storeUrl' => $payoutMayDisburse ? route('disbursements.store') : null,
        'batchUrl' => $payoutMayDisburse ? route('disbursements.show', 0) : null,
    ];
@endphp
@push('styles')
    <link rel="stylesheet" href="{{ \App\Support\PublicAsset::url('css/disbursements.css') }}">
@endpush
@push('scripts')
    <script>RecordsPage.config.payout = @json($payoutConfig);</script>
    <script src="{{ \App\Support\PublicAsset::url('js/records/disbursements.js') }}"></script>
@endpush
