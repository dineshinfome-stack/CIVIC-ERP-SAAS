<div class="modal-header">
    <h5 class="modal-title" id="modelHeading">{{ __('modules.inventory.manageBins') }} - {{ $warehouse->name }}</h5>
    <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span
            aria-hidden="true">&times;</span></button>
</div>
<div class="modal-body">
    <x-form id="createBin">
        <div class="row align-items-end">
            <div class="col-sm-5">
                <x-forms.text fieldId="bin_code" :fieldLabel="__('modules.inventory.binCode')"
                    fieldName="code" fieldRequired="true" fieldPlaceholder="">
                </x-forms.text>
            </div>
            <div class="col-sm-5">
                <x-forms.text fieldId="bin_name" :fieldLabel="__('modules.inventory.binName')"
                    fieldName="name" fieldRequired="true" fieldPlaceholder="">
                </x-forms.text>
            </div>
            <div class="col-sm-2 mb-3">
                <x-forms.button-primary id="save-bin" icon="plus" type="button">@lang('app.add')</x-forms.button-primary>
            </div>
        </div>
    </x-form>

    <div class="table-responsive mt-3">
        <x-table class="table-bordered">
            <x-slot name="thead">
                <th>@lang('modules.inventory.binCode')</th>
                <th>@lang('modules.inventory.binName')</th>
                <th>@lang('app.status')</th>
                <th>@lang('modules.inventory.default')</th>
                <th class="text-right pr-20">@lang('app.action')</th>
            </x-slot>

            @forelse ($bins as $bin)
                <tr id="bin-{{ $bin->id }}">
                    <td>{{ $bin->code }}</td>
                    <td>{{ $bin->name }}</td>
                    <td>
                        @if ($bin->status === 'active')
                            <span class="badge badge-success">@lang('app.active')</span>
                        @else
                            <span class="badge badge-danger">@lang('app.inactive')</span>
                        @endif
                    </td>
                    <td>
                        @if ($bin->is_default_receiving)
                            <span class="badge badge-info">@lang('modules.inventory.defaultReceiving')</span>
                        @endif
                        @if ($bin->is_default_shipping)
                            <span class="badge badge-info">@lang('modules.inventory.defaultShipping')</span>
                        @endif
                    </td>
                    <td class="text-right pr-20">
                        <div class="dropdown d-inline-block">
                            <button class="btn btn-lg f-14 px-2 py-1 text-dark-grey rounded dropdown-toggle"
                                type="button" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false">
                                <i class="fa fa-ellipsis-h"></i>
                            </button>
                            <div class="dropdown-menu dropdown-menu-right border-grey rounded b-shadow-4 p-0">
                                <a class="dropdown-item set-default-receiving" href="javascript:;"
                                    data-bin-id="{{ $bin->id }}">@lang('modules.inventory.setDefaultReceiving')</a>

                                <a class="dropdown-item set-default-shipping" href="javascript:;"
                                    data-bin-id="{{ $bin->id }}">@lang('modules.inventory.setDefaultShipping')</a>

                                @if ($bin->status === 'active')
                                    <a class="dropdown-item deactivate-bin" href="javascript:;"
                                        data-bin-id="{{ $bin->id }}">@lang('app.deactivate')</a>
                                @else
                                    <a class="dropdown-item activate-bin" href="javascript:;"
                                        data-bin-id="{{ $bin->id }}">@lang('app.activate')</a>
                                @endif

                                <a class="dropdown-item delete-bin" href="javascript:;"
                                    data-bin-id="{{ $bin->id }}">@lang('app.delete')</a>
                            </div>
                        </div>
                    </td>
                </tr>
            @empty
                <x-cards.no-record-found-list colspan="5" />
            @endforelse
        </x-table>
    </div>
</div>
<div class="modal-footer">
    <x-forms.button-cancel data-dismiss="modal" class="border-0 mr-3">@lang('app.close')</x-forms.button-cancel>
</div>

<script>
    var warehouseId = {{ $warehouse->id }};

    function reloadBinsModal() {
        var url = "{{ route('warehouse-bins.index', ':id') }}".replace(':id', warehouseId);
        $(MODAL_LG + ' ' + MODAL_HEADING).html('...');
        $.ajaxModal(MODAL_LG, url);
    }

    $('#save-bin').click(function() {
        var url = "{{ route('warehouse-bins.store', ':id') }}".replace(':id', warehouseId);
        $.easyAjax({
            url: url,
            container: '#createBin',
            type: 'POST',
            data: $('#createBin').serialize(),
            success: function(response) {
                if (response.status == 'success') {
                    reloadBinsModal();
                }
            }
        });
    });

    $('body').on('click', '.set-default-receiving, .set-default-shipping', function() {
        var binId = $(this).data('bin-id');
        var isReceiving = $(this).hasClass('set-default-receiving');
        var receivingUrl = "{{ route('warehouse-bins.set_default_receiving', [':warehouse', ':bin']) }}";
        var shippingUrl = "{{ route('warehouse-bins.set_default_shipping', [':warehouse', ':bin']) }}";
        var url = (isReceiving ? receivingUrl : shippingUrl)
            .replace(':warehouse', warehouseId).replace(':bin', binId);

        $.easyAjax({
            url: url,
            type: 'POST',
            blockUI: true,
            success: function(response) {
                if (response.status === 'success') {
                    reloadBinsModal();
                }
            }
        });
    });

    $('body').on('click', '.activate-bin, .deactivate-bin', function() {
        var binId = $(this).data('bin-id');
        var isActivate = $(this).hasClass('activate-bin');
        var url = isActivate ?
            "{{ route('warehouse-bins.activate', [':warehouse', ':bin']) }}".replace(':warehouse', warehouseId).replace(':bin', binId) :
            "{{ route('warehouse-bins.deactivate', [':warehouse', ':bin']) }}".replace(':warehouse', warehouseId).replace(':bin', binId);

        $.easyAjax({
            url: url,
            type: 'POST',
            blockUI: true,
            success: function(response) {
                if (response.status === 'success') {
                    reloadBinsModal();
                }
            }
        });
    });

    $('body').on('click', '.delete-bin', function() {
        var binId = $(this).data('bin-id');

        Swal.fire({
            title: "@lang('messages.sweetAlertTitle')",
            text: "@lang('messages.recoverRecord')",
            icon: 'warning',
            showCancelButton: true,
            focusConfirm: false,
            confirmButtonText: "@lang('messages.confirmDelete')",
            cancelButtonText: "@lang('app.cancel')",
            customClass: {
                confirmButton: 'btn btn-primary mr-3',
                cancelButton: 'btn btn-secondary'
            },
            buttonsStyling: false
        }).then((result) => {
            if (result.isConfirmed) {
                var url = "{{ route('warehouse-bins.destroy', [':warehouse', ':bin']) }}"
                    .replace(':warehouse', warehouseId).replace(':bin', binId);

                $.easyAjax({
                    url: url,
                    type: 'POST',
                    data: {
                        '_method': 'DELETE'
                    },
                    blockUI: true,
                    success: function(response) {
                        if (response.status === 'success') {
                            reloadBinsModal();
                        }
                    }
                });
            }
        });
    });
</script>
