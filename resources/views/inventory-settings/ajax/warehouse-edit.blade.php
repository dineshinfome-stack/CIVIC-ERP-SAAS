<div class="modal-header">
    <h5 class="modal-title" id="modelHeading">@lang('app.edit')</h5>
    <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span
            aria-hidden="true">&times;</span></button>
</div>
<div class="modal-body">
    <x-form id="editWarehouse" method="PUT">
        <div class="row">
            <div class="col-sm-6">
                <x-forms.text fieldId="code" :fieldLabel="__('modules.inventory.warehouseCode')"
                    fieldName="code" fieldRequired="true" :fieldValue="$warehouse->code" fieldPlaceholder="">
                </x-forms.text>
            </div>
            <div class="col-sm-6">
                <x-forms.text fieldId="name" :fieldLabel="__('modules.inventory.warehouseName')"
                    fieldName="name" fieldRequired="true" :fieldValue="$warehouse->name" fieldPlaceholder="">
                </x-forms.text>
            </div>
            <div class="col-sm-12">
                <x-forms.text fieldId="address_line" :fieldLabel="__('modules.inventory.addressLine')"
                    fieldName="address_line" :fieldValue="$warehouse->address_line" fieldPlaceholder="">
                </x-forms.text>
            </div>
        </div>
    </x-form>
</div>
<div class="modal-footer">
    <x-forms.button-cancel data-dismiss="modal" class="border-0 mr-3">@lang('app.cancel')</x-forms.button-cancel>
    <x-forms.button-primary id="update-warehouse" icon="check">@lang('app.save')</x-forms.button-primary>
</div>

<script>
    $('#update-warehouse').click(function() {
        var url = "{{ route('warehouses.update', $warehouse->id) }}";
        $.easyAjax({
            url: url,
            container: '#editWarehouse',
            type: 'POST',
            data: $('#editWarehouse').serialize(),
            success: function(response) {
                if (response.status == 'success') {
                    $(MODAL_LG).modal('hide');
                    window.location.reload();
                }
            }
        });
    });
</script>
