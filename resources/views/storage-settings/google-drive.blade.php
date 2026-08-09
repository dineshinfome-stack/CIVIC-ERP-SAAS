<div class="col-lg-12 googledrive-form">
    <div class="row">
        <div class="col-lg-12">
            @if (isset($googleDriveCredentials) && !empty($googleDriveKeys->refreshToken ?? null))
                <p class="text-success mb-3">
                    <i class="fa fa-check-circle"></i>
                    @lang('app.storageSetting.googleDriveConnected')
                </p>

                <x-forms.button-secondary id="disconnect-google-drive" icon="unlink">
                    @lang('app.storageSetting.disconnectGoogleDrive')
                </x-forms.button-secondary>
            @else
                <p class="text-muted mb-3">
                    @lang('app.storageSetting.googleDriveNotConnected')
                </p>

                <x-forms.button-secondary id="connect-google-drive" icon="link">
                    @lang('app.storageSetting.connectGoogleDrive')
                </x-forms.button-secondary>
            @endif
        </div>
    </div>
</div>

@push('scripts')
    <script>
        $(document).on('click', '#connect-google-drive', function () {
            window.location.href = "{{ route('storage-settings.google-drive.connect') }}";
        });

        $(document).on('click', '#disconnect-google-drive', function () {
            Swal.fire({
                title: "@lang('messages.sweetAlertTitle')",
                text: "@lang('app.storageSetting.googleDriveDisconnectConfirm')",
                icon: 'warning',
                showCancelButton: true,
                focusConfirm: false,
                confirmButtonText: "@lang('app.yes')",
                cancelButtonText: "@lang('app.cancel')",
                customClass: {
                    confirmButton: 'btn btn-primary mr-3',
                    cancelButton: 'btn btn-secondary'
                },
                showClass: {
                    popup: 'swal2-noanimation',
                    backdrop: 'swal2-noanimation'
                },
                buttonsStyling: false
            }).then((result) => {
                if (result.isConfirmed) {
                    $.easyAjax({
                        type: 'POST',
                        url: "{{ route('storage-settings.google-drive.disconnect') }}",
                        data: {
                            '_token': "{{ csrf_token() }}",
                            '_method': 'DELETE'
                        },
                        success: function (response) {
                            if (response.status === 'success') {
                                location.reload();
                            }
                        }
                    });
                }
            });
        });
    </script>
@endpush
