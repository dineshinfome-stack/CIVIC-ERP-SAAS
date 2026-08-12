@php
    $manageInventoryPermission = user()->permission('manage_inventory_settings');
    $canManage = in_array($manageInventoryPermission, ['all', 'added']);
@endphp
<div class="col-lg-12 col-md-12 w-100 p-0">
    <div class="table-responsive">
        <x-table class="table-bordered table-hover">
            <x-slot name="thead">
                <th>@lang('app.name')</th>
                <th>@lang('modules.inventory.trackingMode')</th>
                <th>@lang('modules.inventory.inventoryUnit')</th>
                <th>@lang('modules.inventory.defaultWarehouse')</th>
                <th class="text-right pr-20">@lang('app.action')</th>
            </x-slot>

            @forelse ($products as $product)
                @php
                    $setting = $productInventorySettings->get($product->id);
                    $trackingModeLabel = match ($setting->tracking_mode ?? 'none') {
                        'quantity_only' => __('modules.inventory.trackingModeQuantityOnly'),
                        'batch' => __('modules.inventory.trackingModeBatch'),
                        'serial' => __('modules.inventory.trackingModeSerial'),
                        default => __('modules.inventory.trackingModeNone'),
                    };
                @endphp
                <tr id="product-inventory-{{ $product->id }}">
                    <td>{{ $product->name }}</td>
                    <td>{{ $trackingModeLabel }}</td>
                    <td>{{ $setting->inventoryUnit->unit_type ?? '--' }}</td>
                    <td>{{ $setting->defaultWarehouse->name ?? '--' }}</td>
                    <td class="text-right pr-20">
                        @if ($canManage)
                            <a class="task_view_more d-inline-flex align-items-center edit-product-inventory"
                                href="javascript:;" data-product-id="{{ $product->id }}">
                                <i class="fa fa-edit mr-1"></i> @lang('app.edit')
                            </a>
                        @endif
                    </td>
                </tr>
            @empty
                <x-cards.no-record-found-list colspan="5" />
            @endforelse
        </x-table>
    </div>
</div>

<script>
    $('body').on('click', '.edit-product-inventory', function() {
        var id = $(this).data('product-id');
        var url = "{{ route('product-inventory-settings.edit', ':id') }}".replace(':id', id);

        $(MODAL_LG + ' ' + MODAL_HEADING).html('...');
        $.ajaxModal(MODAL_LG, url);
    });
</script>
