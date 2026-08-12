@php
    $manageInventoryPermission = user()->permission('manage_inventory_settings');
    $canManage = in_array($manageInventoryPermission, ['all', 'added']);
@endphp
<div class="col-lg-12 col-md-12 w-100 p-0">
    <div class="table-responsive">
        <x-table class="table-bordered table-hover">
            <x-slot name="thead">
                <th>@lang('modules.inventory.warehouseCode')</th>
                <th>@lang('modules.inventory.warehouseName')</th>
                <th>@lang('app.status')</th>
                <th class="text-right pr-20">@lang('app.action')</th>
            </x-slot>

            @forelse ($warehouses as $warehouse)
                <tr id="warehouse-{{ $warehouse->id }}">
                    <td>{{ $warehouse->code }}</td>
                    <td>{{ $warehouse->name }}</td>
                    <td>
                        @if ($warehouse->status === 'active')
                            <span class="badge badge-success">@lang('app.active')</span>
                        @else
                            <span class="badge badge-danger">@lang('app.inactive')</span>
                        @endif
                    </td>
                    <td class="text-right pr-20">
                        @if ($canManage)
                            <div class="dropdown d-inline-block">
                                <button class="btn btn-lg f-14 px-2 py-1 text-dark-grey rounded dropdown-toggle"
                                    type="button" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false">
                                    <i class="fa fa-ellipsis-h"></i>
                                </button>
                                <div class="dropdown-menu dropdown-menu-right border-grey rounded b-shadow-4 p-0">
                                    <a class="dropdown-item edit-warehouse" href="javascript:;"
                                        data-warehouse-id="{{ $warehouse->id }}">@lang('app.edit')</a>

                                    <a class="dropdown-item manage-bins" href="javascript:;"
                                        data-warehouse-id="{{ $warehouse->id }}">@lang('modules.inventory.manageBins')</a>

                                    <a class="dropdown-item set-default-warehouse" href="javascript:;"
                                        data-warehouse-id="{{ $warehouse->id }}">@lang('modules.inventory.setDefault')</a>

                                    @if ($warehouse->status === 'active')
                                        <a class="dropdown-item deactivate-warehouse" href="javascript:;"
                                            data-warehouse-id="{{ $warehouse->id }}">@lang('app.deactivate')</a>
                                    @else
                                        <a class="dropdown-item activate-warehouse" href="javascript:;"
                                            data-warehouse-id="{{ $warehouse->id }}">@lang('app.activate')</a>
                                    @endif

                                    <a class="dropdown-item delete-warehouse" href="javascript:;"
                                        data-warehouse-id="{{ $warehouse->id }}">@lang('app.delete')</a>
                                </div>
                            </div>
                        @endif
                    </td>
                </tr>
            @empty
                <x-cards.no-record-found-list colspan="4" />
            @endforelse
        </x-table>
    </div>
</div>

<script>
    $('body').on('click', '.edit-warehouse', function() {
        var id = $(this).data('warehouse-id');
        var url = "{{ route('warehouses.edit', ':id') }}".replace(':id', id);

        $(MODAL_LG + ' ' + MODAL_HEADING).html('...');
        $.ajaxModal(MODAL_LG, url);
    });

    $('body').on('click', '.manage-bins', function() {
        var id = $(this).data('warehouse-id');
        var url = "{{ route('warehouse-bins.index', ':id') }}".replace(':id', id);

        $(MODAL_LG + ' ' + MODAL_HEADING).html('...');
        $.ajaxModal(MODAL_LG, url);
    });

    $('body').on('click', '.set-default-warehouse', function() {
        var id = $(this).data('warehouse-id');
        var url = "{{ route('warehouses.set_default', ':id') }}".replace(':id', id);

        $.easyAjax({
            url: url,
            type: 'POST',
            blockUI: true,
            success: function(response) {
                if (response.status === 'success') {
                    window.location.reload();
                }
            }
        });
    });

    $('body').on('click', '.activate-warehouse, .deactivate-warehouse', function() {
        var id = $(this).data('warehouse-id');
        var isActivate = $(this).hasClass('activate-warehouse');
        var url = isActivate ?
            "{{ route('warehouses.activate', ':id') }}".replace(':id', id) :
            "{{ route('warehouses.deactivate', ':id') }}".replace(':id', id);

        $.easyAjax({
            url: url,
            type: 'POST',
            blockUI: true,
            success: function(response) {
                if (response.status === 'success') {
                    window.location.reload();
                }
            }
        });
    });

    $('body').on('click', '.delete-warehouse', function() {
        var id = $(this).data('warehouse-id');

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
                var url = "{{ route('warehouses.destroy', ':id') }}".replace(':id', id);

                $.easyAjax({
                    url: url,
                    type: 'POST',
                    data: {
                        '_method': 'DELETE'
                    },
                    blockUI: true,
                    success: function(response) {
                        if (response.status === 'success') {
                            window.location.reload();
                        }
                    }
                });
            }
        });
    });
</script>
