<div class="modal-header">
    <h5 class="modal-title" id="modelHeading">@lang('modules.inventory.addWarehouse')</h5>
    <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span
            aria-hidden="true">&times;</span></button>
</div>
<div class="modal-body">
    <x-form id="createWarehouse">
        <div class="row">
            <div class="col-sm-6">
                <x-forms.text fieldId="code" :fieldLabel="__('modules.inventory.warehouseCode')"
                    fieldName="code" fieldRequired="true" fieldPlaceholder="">
                </x-forms.text>
            </div>
            <div class="col-sm-6">
                <x-forms.text fieldId="name" :fieldLabel="__('modules.inventory.warehouseName')"
                    fieldName="name" fieldRequired="true" fieldPlaceholder="">
                </x-forms.text>
            </div>
            <div class="col-sm-12">
                <x-forms.text fieldId="address_line" :fieldLabel="__('modules.inventory.addressLine')"
                    fieldName="address_line" fieldPlaceholder="">
                </x-forms.text>
            </div>
        </div>
    </x-form>
</div>
<div class="modal-footer">
    <x-forms.button-cancel data-dismiss="modal" class="border-0 mr-3">@lang('app.cancel')</x-forms.button-cancel>
    <x-forms.button-primary id="save-warehouse" icon="check">@lang('app.save')</x-forms.button-primary>
</div>

<script>
    $('#save-warehouse').click(function() {
        var url = "{{ route('warehouses.store') }}";
        $.easyAjax({
            url: url,
            container: '#createWarehouse',
            type: 'POST',
            data: $('#createWarehouse').serialize(),
            success: function(response) {
                if (response.status == 'success') {
                    $(MODAL_LG).modal('hide');
                    window.location.reload();
                }
            }
        });
    });
</script>
