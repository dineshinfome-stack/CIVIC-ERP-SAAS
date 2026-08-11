@extends('layouts.app')

@section('content')

    <!-- SETTINGS START -->
    <div class="w-100 d-flex ">

        @include('sections.setting-sidebar')

        <x-setting-card>
            <x-slot name="header">
                <div class="s-b-n-header" id="tabs">
                    <nav class="tabs px-4 border-bottom-grey">
                        <div class="nav" id="nav-tab" role="tablist">
                            <a class="nav-item nav-link f-15 status"
                                href="{{ route('inventory-settings.index') }}?tab=status" role="tab"
                                aria-controls="nav-status" aria-selected="true">@lang('modules.inventory.status')
                            </a>

                            <a class="nav-item nav-link f-15 warehouses"
                                href="{{ route('inventory-settings.index') }}?tab=warehouses" role="tab"
                                aria-controls="nav-warehouses" aria-selected="true">@lang('modules.inventory.warehouses')
                            </a>

                            <a class="nav-item nav-link f-15 products"
                                href="{{ route('inventory-settings.index') }}?tab=products" role="tab"
                                aria-controls="nav-products" aria-selected="true">@lang('modules.inventory.products')
                            </a>
                        </div>
                    </nav>
                </div>
            </x-slot>

            <x-slot name="buttons">
                <div class="row">
                    <div class="col-md-12 mb-3">
                        <x-forms.button-primary id="addWarehouse" icon="plus"
                            class="btn btn-primary mb-2 actionBtn warehouses-btn" type="button">
                            @lang('modules.inventory.addWarehouse')
                        </x-forms.button-primary>
                    </div>
                </div>
            </x-slot>

            @include($view)

        </x-setting-card>

    </div>
    <!-- SETTINGS END -->
@endsection

@push('scripts')
<script>

    $('.nav-item').removeClass('active');
    const activeTab = "{{ $activeTab }}";
    $('.' + activeTab).addClass('active');

    showBtn(activeTab);

    function showBtn(activeTab) {
        $('.actionBtn').addClass('d-none');
        $('.' + activeTab + '-btn').removeClass('d-none');
    }

    $("body").on("click", "#editSettings .nav a", function(event) {
        event.preventDefault();

        $('.nav-item').removeClass('active');
        $(this).addClass('active');

        const requestUrl = this.href;

        $.easyAjax({
            url: requestUrl,
            blockUI: true,
            container: "#nav-tabContent",
            historyPush: true,
            success: function(response) {
                if (response.status == "success") {
                    showBtn(response.activeTab);

                    $('#nav-tabContent').html(response.html);
                    init('#nav-tabContent');
                }
            }
        });
    });

    $('body').on('click', '#addWarehouse', function() {
        var url = "{{ route('warehouses.create') }}";
        $(MODAL_LG + ' ' + MODAL_HEADING).html('...');
        $.ajaxModal(MODAL_LG, url);
    });

</script>
@endpush
