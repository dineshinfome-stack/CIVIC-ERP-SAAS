<div class="modal-header">
    <h5 class="modal-title" id="modelHeading">{{ __('modules.inventory.editInventorySetting') }} - {{ $product->name }}</h5>
    <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span
            aria-hidden="true">&times;</span></button>
</div>
<div class="modal-body">
    <x-form id="editProductInventorySetting" method="PUT">
        <div class="row">
            <div class="col-sm-6">
                <x-forms.select fieldId="tracking_mode" :fieldLabel="__('modules.inventory.trackingMode')"
                    fieldName="tracking_mode" fieldRequired="true">
                    <option value="none" @selected(($productInventorySetting->tracking_mode ?? 'none') === 'none')>
                        @lang('modules.inventory.trackingModeNone')</option>
                    <option value="quantity_only" @selected(($productInventorySetting->tracking_mode ?? '') === 'quantity_only')>
                        @lang('modules.inventory.trackingModeQuantityOnly')</option>
                </x-forms.select>
            </div>
            <div class="col-sm-6">
                <x-forms.select fieldId="inventory_unit_id" :fieldLabel="__('modules.inventory.inventoryUnit')"
                    fieldName="inventory_unit_id">
                    <option value="">--</option>
                    @foreach ($units as $unit)
                        <option value="{{ $unit->id }}"
                            @selected(optional($productInventorySetting)->inventory_unit_id == $unit->id)>
                            {{ $unit->unit_type }}
                        </option>
                    @endforeach
                </x-forms.select>
            </div>
            <div class="col-sm-6">
                <x-forms.text fieldId="reorder_level" :fieldLabel="__('modules.inventory.reorderLevel')"
                    fieldName="reorder_level" :fieldValue="$productInventorySetting->reorder_level ?? ''" fieldPlaceholder="">
                </x-forms.text>
            </div>
            <div class="col-sm-6">
                <x-forms.select fieldId="default_warehouse_id" :fieldLabel="__('modules.inventory.defaultWarehouse')"
                    fieldName="default_warehouse_id">
                    <option value="">--</option>
                    @foreach ($warehouses as $warehouse)
                        <option value="{{ $warehouse->id }}"
                            @selected(optional($productInventorySetting)->default_warehouse_id == $warehouse->id)>
                            {{ $warehouse->name }}
                        </option>
                    @endforeach
                </x-forms.select>
            </div>
            <div class="col-sm-12">
                <x-forms.select fieldId="negative_stock_policy" :fieldLabel="__('modules.inventory.negativeStockPolicy')"
                    fieldName="negative_stock_policy" fieldRequired="true">
                    <option value="inherit_company" @selected(($productInventorySetting->negative_stock_policy ?? 'inherit_company') === 'inherit_company')>
                        @lang('modules.inventory.inheritCompany')</option>
                    <option value="block" @selected(($productInventorySetting->negative_stock_policy ?? '') === 'block')>
                        @lang('app.block')</option>
                    <option value="allow" @selected(($productInventorySetting->negative_stock_policy ?? '') === 'allow')>
                        @lang('app.allow')</option>
                </x-forms.select>
            </div>
        </div>
    </x-form>
</div>
<div class="modal-footer">
    <x-forms.button-cancel data-dismiss="modal" class="border-0 mr-3">@lang('app.cancel')</x-forms.button-cancel>
    <x-forms.button-primary id="save-product-inventory-setting" icon="check">@lang('app.save')</x-forms.button-primary>
</div>

<script>
    $('#save-product-inventory-setting').click(function() {
        var url = "{{ route('product-inventory-settings.update', $product->id) }}";
        $.easyAjax({
            url: url,
            container: '#editProductInventorySetting',
            type: 'POST',
            data: $('#editProductInventorySetting').serialize(),
            success: function(response) {
                if (response.status == 'success') {
                    $(MODAL_LG).modal('hide');
                    window.location.reload();
                }
            }
        });
    });
</script>
