@php
    $manageInventoryPermission = user()->permission('manage_inventory_settings');
    $canManage = in_array($manageInventoryPermission, ['all', 'added']);
@endphp
<div class="col-12 p-20">
    @if (is_null($settings))
        <x-alert type="info" icon="info-circle">
            @lang('modules.inventory.notConfigured')
        </x-alert>
    @else
        <x-cards.data-row :label="__('modules.inventory.lifecycleState')" :value="ucfirst($settings->lifecycle_state)" />
        <x-cards.data-row :label="__('modules.inventory.negativeStockPolicy')" :value="ucfirst($settings->negative_stock_policy)" />
        <x-cards.data-row :label="__('modules.inventory.defaultWarehouse')"
            :value="$settings->defaultWarehouse->name ?? __('modules.inventory.notConfiguredShort')" />
        <x-cards.data-row :label="__('modules.inventory.cutoverAt')" :value="$settings->cutover_at ?? '--'" />

        <div class="mt-4">
            @if ($canManage && $settings->lifecycle_state === \App\Models\InventorySetting::STATE_DISABLED)
                <x-forms.button-primary id="start-preparing" icon="check">
                    @lang('modules.inventory.startPreparing')
                </x-forms.button-primary>
            @endif

            @if ($canManage && $settings->lifecycle_state === \App\Models\InventorySetting::STATE_PREPARING)
                <x-forms.button-cancel id="cancel-preparing" class="border-0">
                    @lang('modules.inventory.cancelPreparing')
                </x-forms.button-cancel>
            @endif
        </div>

        @if (!is_null($gateResult))
            <div class="mt-4">
                <h4 class="f-16 mb-3">@lang('modules.inventory.activationGates')</h4>
                <x-table class="table-bordered">
                    <x-slot name="thead">
                        <th>@lang('app.name')</th>
                        <th>@lang('app.status')</th>
                        <th>@lang('app.reason')</th>
                    </x-slot>
                    @foreach ($gateResult->gates() as $gateName => $gate)
                        <tr>
                            <td>{{ $gateName }}</td>
                            <td>
                                @if ($gate['passed'])
                                    <span class="badge badge-success">@lang('app.yes')</span>
                                @else
                                    <span class="badge badge-danger">@lang('app.no')</span>
                                @endif
                            </td>
                            <td>{{ $gate['reason'] }}</td>
                        </tr>
                    @endforeach
                </x-table>
            </div>
        @endif
    @endif
</div>

<script>
    $('body').on('click', '#start-preparing', function() {
        var url = "{{ route('inventory-settings.start_preparing') }}";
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

    $('body').on('click', '#cancel-preparing', function() {
        var url = "{{ route('inventory-settings.cancel_preparing') }}";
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
</script>
