@extends('back.layouts.backend')
@push('css_before')
    <link rel="stylesheet" href="{{ \App\Helpers\Asset::url('js/plugins/select2/css/select2.min.css') }}">
@endpush

@section('content')

    <div class="admin-page-hero">
        <div class="content content-full">
            <div class="admin-page-heading">
                <div>
                    <div class="admin-page-kicker"><i class="fa-duotone fa-receipt"></i> Narudžbe</div>
                    <h1 class="admin-page-title">Uredi narudžbu #{{ $order->id }}</h1>
                    <p class="admin-page-description">Ažurirajte artikle, podatke kupca, plaćanje, dostavu i povijest obrade.</p>
                </div>
                <div class="admin-page-actions">
                    <a class="btn btn-secondary" href="{{ route('orders.show', ['order' => $order]) }}"><i class="fa-duotone fa-arrow-left mr-1"></i> Pregled narudžbe</a>
                </div>
            </div>
        </div>
    </div>


    <!-- Page Content -->
    <div class="content admin-form-page admin-order-edit">
        @include('back.layouts.partials.session')

        <form action="{{ isset($order) ? route('orders.update', ['order' => $order]) : route('orders.store') }}" method="POST" enctype="multipart/form-data">
        @csrf
        @if (isset($order))
            {{ method_field('PATCH') }}
        @endif

        <!-- Products -->
            <div class="block block-rounded" id="ag-order-products-app">
                <div class="block-header block-header-default">
                    <h3 class="block-title">Artikli</h3>
                </div>
                <div class="block-content">
                    <ag-order-products
                            products="{{ isset($order) ? json_encode($order->products) : '' }}"
                            totals="{{ isset($order) ? json_encode($order->totals) : '' }}"
                            products_autocomplete_url="{{ route('products.autocomplete') }}">
                    </ag-order-products>
                </div>
            </div>
            <!-- END Products -->

            <!-- Customer -->
            <div class="row">
                <div class="col-sm-7">
                    <!-- Billing Address -->
                    <div class="block block-rounded">
                        <div class="block-header block-header-default">
                            <h3 class="block-title">{{ isset($order) && in_array($order->source, ['ios', 'android'], true) ? 'Primatelj i adresa dostave' : 'Kupac' }}</h3>
                            <div class="block-options">
                                @if (isset($order) && $order->user_id)
                                    <span class="small text-gray mr-3">Kupac je registriran</span><i class="fa fa-user text-success"></i>
                                @else
                                    <span class="small font-weight-light mr-3">Kupac nije registriran</span><i class="fa fa-user text-danger-light"></i>
                                @endif
                            </div>
                        </div>
                        <div class="block-content">
                            <div class="row justify-content-center push">
                                <div class="col-md-11">
                                    <div class="form-group row items-push">
                                        <div class="col-md-6">
                                            <label for="fname-input">Ime</label>
                                            <input type="text" class="form-control" id="fname-input" name="fname" placeholder="Upišite ime kupca" value="{{ isset($order) ? $order->shipping_fname : old('fname') }}">
                                        </div>
                                        <div class="col-md-6">
                                            <label for="lname-input">Prezime</label>
                                            <input type="text" class="form-control" id="lname-input" name="lname" placeholder="Upišite prezime kupca" value="{{ isset($order) ? $order->shipping_lname : old('lname') }}">
                                        </div>

                                        <div class="col-md-12">
                                            <label for="address-input">Adresa</label>
                                            <input type="text" class="form-control" id="address-input" name="address" placeholder="Upišite adresu kupca" value="{{ isset($order) ? $order->shipping_address : old('address') }}">
                                        </div>

                                        <div class="col-md-3">
                                            <label for="zip-input">Poštanski br.</label>
                                            <input type="text" class="form-control" id="zip-input" name="zip" placeholder="Upišite poštanski broj kupca" value="{{ isset($order) ? $order->shipping_zip : old('zip') }}">
                                        </div>
                                        <div class="col-md-4">
                                            <label for="city-input">Grad</label>
                                            <input type="text" class="form-control" id="city-input" name="city" placeholder="Upišite grad kupca" value="{{ isset($order) ? $order->shipping_city : old('city') }}">
                                        </div>
                                        <div class="col-md-5">
                                            <label for="state-input">Država</label>
                                            <input type="text" class="form-control" id="state-input" name="state" placeholder="Upišite državu kupca" value="{{ isset($order) ? $order->shipping_state : old('state') }}">
                                        </div>

                                        <div class="col-md-6">
                                            <label for="phone-input">Telefon</label>
                                            <input type="text" class="form-control" id="phone-input" name="phone" placeholder="Upišite telefon kupca" value="{{ isset($order) ? $order->shipping_phone : old('phone') }}">
                                        </div>
                                        <div class="col-md-6">
                                            <label for="email-input">Email</label>
                                            <input type="text" class="form-control" id="email-input" name="email" placeholder="Upišite email kupca" value="{{ isset($order) ? $order->shipping_email : old('email') }}">
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <!-- END Billing Address -->
                    @if(isset($order) && in_array($order->source, ['ios', 'android'], true))
                        @include('back.order.partials.mobile-billing')
                    @endif
                </div>
                <div class="col-sm-5">
                    <!-- Shipping -->
                    <div class="block block-rounded">
                        <div class="block-header block-header-default">
                            <h3 class="block-title">Način dostave</h3>
                        </div>
                        <div class="block-content">


                            <div class="row mb-4">
                                <div class="col-md-8">
                                    <label for="shipping-select">Dostava</label>
                                    <select class="js-select2 form-control" id="shipping-select" name="shipping" style="width: 100%;" data-placeholder="Odaberite način dostave...">
                                        <option></option>


                                        @foreach ($shippings as $shipping)
                                            <option value="{{ $shipping->code }}" {{ ((isset($order)) and ($order->shipping_code == $shipping->code)) ? 'selected' : '' }}>{{ $shipping->title }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="col-md-4">
                                    <label for="shipping-amount-input">Iznos</label>
                                    <input type="text" class="form-control" id="shipping-amount-input"
                                           name="shipping_amount" placeholder="Upišite iznos"
                                           value="{{ isset($order) ? $shippingAmount : old('shipping_amount') }}">
                                </div>
                            </div>
                        </div>
                    </div>
                    <!-- Payments -->
                    <div class="block block-rounded">
                        <div class="block-header block-header-default">
                            <h3 class="block-title">Način plaćanja</h3>
                        </div>
                        <div class="block-content">
                            <div class="row mb-4">
                                <div class="col-md-8">
                                    <label for="payment-select">Plaćanje</label>
                                    <select class="js-select2 form-control" id="payment-select" name="payment" style="width: 100%;" data-placeholder="Odaberite način plaćanja...">
                                        <option></option>
                                        @foreach ($payments as $payment)
                                            <option value="{{ $payment->code }}" {{ ((isset($order)) and ($order->payment_code == $payment->code)) ? 'selected' : '' }}>{{ $payment->title }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="col-md-4">
                                    <label for="payment-amount-input">Iznos</label>
                                    <input type="text" class="form-control" id="payment-amount-input" name="payment_amount" placeholder="Upišite iznos" value="{{ isset($order) ? $paymentAmount : old('payment_amount') }}">
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <!-- END Customer -->

            <!-- Log Messages -->
            <div class="block block-rounded">
                <div class="block-header block-header-default admin-order-history-header">
                    <h3 class="block-title">Povijest narudžbe</h3>
                    <div class="admin-order-history-actions">
                        <button type="button" class="btn btn-secondary" id="btn-add-comment">
                            <i class="fa-duotone fa-message-plus mr-1"></i> Dodaj komentar
                        </button>
                        <div class="dropdown">
                            <button type="button" class="btn btn-secondary" id="dropdown-ecom-filters" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false">
                            <i class="fa-duotone fa-arrows-rotate mr-1"></i> Promijeni status
                                <i class="fa fa-angle-down ml-1"></i>
                            </button>
                            <div class="dropdown-menu dropdown-menu-right" aria-labelledby="dropdown-ecom-filters">
                                @foreach ($statuses as $status)
                                    <a class="dropdown-item d-flex align-items-center justify-content-between" href="javascript:setStatus({{ $status->id }});">
                                        <span class="badge badge-pill badge-{{ $status->color }}">{{ $status->title }}</span>
                                    </a>
                                @endforeach
                            </div>
                        </div>
                    </div>
                </div>

                <div class="block-content">
                    <table class="table table-borderless table-striped table-vcenter admin-order-history-table">
                        <tbody id="order-history-list">
                        @foreach ($order->history as $record)
                            @include('back.order.partials.history-row')
                        @endforeach
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="admin-form-actions">
                <a class="btn btn-secondary" href="{{ route('orders.show', ['order' => $order]) }}">Odustani</a>
                <button type="submit" class="btn btn-primary">
                    <i class="fa-duotone fa-floppy-disk mr-1"></i> Spremi narudžbu
                </button>
            </div>

        </form>
    </div>
    <!-- END Page Content -->

@endsection

@push('modals')
    <div class="modal fade" id="comment-modal" tabindex="-1" role="dialog" aria-labelledby="comment--modal" aria-hidden="true">
        <div class="modal-dialog modal-dialog-popout" role="document">
            <div class="modal-content rounded">
                <div class="block block-themed block-transparent mb-0">
                    <div class="block-header bg-primary">
                        <h3 class="block-title">Dodaj komentar</h3>
                        <div class="block-options">
                            <a class="text-muted font-size-h3" href="#" data-dismiss="modal" aria-label="Close">
                                <i class="fa fa-times"></i>
                            </a>
                        </div>
                    </div>
                    <div class="block-content">
                        <div class="row justify-content-center mb-3">
                            <div class="col-md-12">
                                <div class="form-group mb-4">
                                    <label for="status-select">Promjeni status</label>
                                    <select class="js-select2 form-control" id="status-select" name="status" style="width: 100%;" data-placeholder="Promjeni status narudžbe">
                                        <option value="0">Bez Promjene statusa...</option>
                                        @foreach ($statuses as $status)
                                            <option value="{{ $status->id }}">{{ $status->title }}</option>
                                        @endforeach
                                    </select>
                                </div>

                                <div class="form-group">
                                    <label for="comment-input">Komentar</label>
                                    <textarea class="form-control" name="comment" id="comment-input" rows="7"></textarea>
                                </div>

                                <input type="hidden" name="order_id" value="{{ $order->id }}">
                            </div>
                        </div>
                    </div>
                    <div class="block-content block-content-full text-right bg-light">
                        <a class="btn btn-sm btn-light" data-dismiss="modal" aria-label="Close">
                            Odustani <i class="fa fa-times ml-2"></i>
                        </a>
                        <button type="button" class="btn btn-sm btn-primary" onclick="event.preventDefault(); changeStatus();">
                            Snimi <i class="fa fa-arrow-right ml-2"></i>
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endpush

@push('js_after')
    <script src="{{ \App\Helpers\Asset::url('js/vue.js') }}"></script>
    <script src="{{ \App\Helpers\Asset::url('js/components/ag-order-products.js') }}"></script>

    <script src="{{ \App\Helpers\Asset::url('js/plugins/select2/js/select2.full.min.js') }}"></script>
    <script>
        $(() => {
            $('#shipping-select').select2({});
            $('#payment-select').select2({});

            $('#status-select').select2({});

            $('#btn-add-comment').on('click', () => {
                $('#comment-modal').modal('show');
                $('#status-select').val(0);
                $('#status-select').trigger('change');
            });
        })

        /**
         *
         * @param status
         */
        function setStatus(status) {
            $('#comment-modal').modal('show');
            $('#status-select').val(status);
            $('#status-select').trigger('change');
        }

        /**
         *
         */
        function changeStatus() {
            let item = {
                order_id: {{ $order->id }},
                comment: $('#comment-input').val(),
                status: $('#status-select').val()
            };

            axios.post("{{ route('api.order.status.change') }}", item)
            .then(response => {
                console.log(response.data)
                if (response.data.message) {
                    $('#comment-modal').modal('hide');
                    $('#comment-input').val('');

                    if (response.data.history_html) {
                        $('#order-history-list').prepend(response.data.history_html);
                    }

                    successToast.fire({
                        timer: 1500,
                        text: response.data.message,
                    })

                } else {
                    return errorToast.fire(response.data.error);
                }
            });
        }
    </script>

@endpush
