<!-- Footer-->
<footer class="bg-light pt-5" style="background-image: url({{ asset('media/img/farmer.png') }});background-repeat: repeat">
    @php
        $isEnglish = app()->getLocale() === \App\Helpers\LocaleHelper::ENGLISH_LOCALE;
    @endphp

    <div class="container pt-2 pb-3">
        <div class="row">
            <div class="col-md-5 text-center text-md-start mb-4">
                <div class="text-nowrap mb-3 d-none d-sm-block"><a class="d-inline-block align-middle mt-n2 me-2" href="#"><img class="d-block" src="{{ asset('media/img/logodark.svg') }}" width="180" height="76" alt="Antikvarijat Biblos"></a></div>
                <p class="fs-md text-dark  pb-1 d-none d-sm-block">{{ __('front.footer.intro_line_1') }}<br> {{ __('front.footer.intro_line_2') }}</p>
                <h6 class="d-inline-block pe-3 me-3 border-end border-light"><span class="text-primary">{{ $products }} </span><span class="fw-normal text-dark">{{ __('front.footer.items') }}</span></h6>
                <h6 class="d-inline-block pe-3 me-3 "><span class="text-primary">{{ $customers }} </span><span class="fw-normal text-dark">{{ __('front.footer.customers') }}</span></h6>

                <div class="widget footer-social-links mt-4">
                    <a class="btn-social bs-drk bs-instagram" href="https://www.instagram.com/antikvarijat_biblos/"><i class="fa-brands fa-instagram" aria-hidden="true"></i></a>
                    <a class="btn-social bs-dark bs-facebook" href="https://www.facebook.com/AntikvarijatBiblos/"><i class="fa-brands fa-facebook-f" aria-hidden="true"></i></a>
                    <div class="google-review-badge">
                        <a class="btn-social bs-dark bs-google d-inline-flex w-auto align-items-center justify-content-center gap-2 px-3" href="https://www.google.com/maps?cid=13117805627465473758" target="_blank" rel="noopener noreferrer" aria-label="Google recenzije">
                            <i class="fa-brands fa-google" aria-hidden="true"></i>
                            <span>Google recenzije</span>
                        </a>
                        @if ($googleRating)
                            @php
                                $rating = (float) $googleRating['rating'];
                                $ratingText = number_format($rating, 1, $isEnglish ? '.' : ',', '');
                                $reviewCount = (int) $googleRating['review_count'];
                                $reviewCountText = number_format($reviewCount, 0, $isEnglish ? '.' : ',', $isEnglish ? ',' : '.');
                            @endphp
                            <a class="google-review-summary" href="https://www.google.com/maps?cid=13117805627465473758" target="_blank" rel="noopener noreferrer" aria-label="{{ __('front.footer.google_rating_label', ['rating' => $ratingText, 'count' => $reviewCountText]) }}">
                                <strong class="google-review-summary__rating">{{ $ratingText }}</strong>
                                <span class="star-rating" aria-hidden="true">
                                    @for ($star = 1; $star <= 5; $star++)
                                        @if ($rating >= $star - 0.25)
                                            <i class="star-rating-icon fa-solid fa-star active"></i>
                                        @elseif ($rating >= $star - 0.75)
                                            <i class="star-rating-icon fa-solid fa-star-half-stroke active"></i>
                                        @else
                                            <i class="star-rating-icon fa-regular fa-star"></i>
                                        @endif
                                    @endfor
                                </span>
                                <span class="google-review-summary__count">({{ $reviewCountText }})</span>
                            </a>
                        @endif
                    </div>
                </div>
            </div>
            <!-- Mobile dropdown menu (visible on screens below md)-->
            <div class="col-12 d-md-none text-center mb-0 pb-0">
                <div class="btn-group dropdown d-block mx-auto mb-3">
                    <button class="btn btn-outline-dark border-dark dropdown-toggle" type="button" data-bs-toggle="dropdown">{{ __('front.footer.purchase_terms') }}</button>
                    <ul class="dropdown-menu my-1">
                        @if (config('price_lists.enabled'))
                            <li><a class="dropdown-item" href="{{ \App\Helpers\LocaleHelper::route('price-lists.index') }}">{{ $isEnglish ? 'Price lists' : 'Cjenici' }}</a></li>
                        @endif
                        @foreach ($uvjeti_kupnje as $page)
                            <li><a class="dropdown-item" href="{{ \App\Helpers\LocaleHelper::route('catalog.route.page', ['page' => $page]) }}">{{ $page->title }}</a></li>
                        @endforeach
                        <li><a class="dropdown-item" href="{{ \App\Helpers\LocaleHelper::route('contract-withdrawal.create') }}">{{ __('front.footer.contract_withdrawal') }}</a></li>
                        <li><a class="dropdown-item" href="{{ \App\Helpers\LocaleHelper::route('otkup.knjiga') }}">{{ __('front.footer.book_purchase') }}</a></li>
                        <li><a class="dropdown-item" href="{{ \App\Helpers\LocaleHelper::route('kontakt') }}">{{ __('front.footer.contact_us') }}</a></li>

                    </ul>
                </div>
            </div>
            <!-- Desktop menu (visible on screens above md)-->
            <div class="col-md-3 d-none d-md-block text-center text-md-start mb-4">
                <div class="widget widget-links widget-dark pb-2">
                    <h3 class="widget-title text-dark">{{ __('front.footer.purchase_terms') }}</h3>
                    <ul class="widget-list">
                        @if (config('price_lists.enabled'))
                            <li class="widget-list-item"><a class="widget-list-link" href="{{ \App\Helpers\LocaleHelper::route('price-lists.index') }}">{{ $isEnglish ? 'Price lists' : 'Cjenici' }}</a></li>
                        @endif
                        @foreach ($uvjeti_kupnje as $page)
                            <li class="widget-list-item"><a class="widget-list-link" href="{{ \App\Helpers\LocaleHelper::route('catalog.route.page', ['page' => $page]) }}">{{ $page->title }}</a></li>
                        @endforeach
                        <li class="widget-list-item">
                            <a class="widget-list-link" href="{{ \App\Helpers\LocaleHelper::route('contract-withdrawal.create') }}">{{ __('front.footer.contract_withdrawal') }}</a>
                        </li>
                        <li class="widget-list-item"><a class="widget-list-link" href="{{ \App\Helpers\LocaleHelper::route('otkup.knjiga') }}">{{ __('front.footer.book_purchase') }}</a></li>
                        <li class="widget-list-item"><a class="widget-list-link" href="{{ \App\Helpers\LocaleHelper::route('kontakt') }}">{{ __('front.footer.contact_us') }}</a></li>
                    </ul>
                </div>
            </div>
            <div class="col-md-4 d-none d-md-block text-center text-md-start mb-4">
                <div class="widget widget-links widget-dark pb-2">
                    <h3 class="widget-title text-dark">{{ __('front.footer.contact_us') }}</h3>
                    <ul class="widget-list  ">
                        <li class="widget-list-item"><a class="widget-list-link" href="tel:+38514816574">Tel:  +385 1 48 16 574</a></li>
                        <li class="widget-list-item"><a class="widget-list-link" href="mailto:info@antikvarijat-biblos.hr">E-mail: info@antikvarijat-biblos.hr</a></li>

                        <li class="widget-list-item"><a class="widget-list-link"  href="https://www.google.com/maps/place/Biblos/@45.810942,15.9794894,17.53z/data=!4m5!3m4!1s0x4765d7aac4f8b023:0xb60bceb791b31ede!8m2!3d45.8106161!4d15.9816921?hl=hr" target="_blank" >{{ __('front.footer.address') }}: {{ __('front.general.address_value') }}</a></li>


                        <li class="widget-list-item"><a class="widget-list-link" href="{{ \App\Helpers\LocaleHelper::route('kontakt') }}"> {{ __('front.footer.opening_hours') }}:

                        {{ __('front.general.opening_hours_weekdays') }}
                        {{ __('front.general.opening_hours_saturday') }}</a></li>
                    </ul>

                </div>
            </div>
        </div>
    </div>


    <!-- Second row-->
    <div class="pt-1 pt-lg-4">

        <div class="container-fluid bg-accent">
        <div class="container">

            <div class="row pt-3 pb-3 d-none d-sm-flex">
                <div class="col-md-3 col-sm-6 my-2">
                    <div class="d-flex">
                        <i class="fa-duotone fa-gift text-primary" style="font-size: 2.25rem;"></i>
                        <div class="ps-3">
                            <h6 class="fs-base text-light mb-1">{{ __('front.footer.free_delivery') }}</h6>
                            <p class="mb-0 fs-ms text-light opacity-50">{{ __('front.footer.free_delivery_text') }}</p>
                        </div>
                    </div>
                </div>
                <div class="col-md-3 col-sm-6 my-2">
                    <div class="d-flex">
                        <i class="fa-duotone fa-shield-check text-primary" style="font-size: 2.25rem;"></i>
                        <div class="ps-3">
                            <h6 class="fs-base text-light mb-1">{{ __('front.footer.buyer_protection') }}</h6>
                            <p class="mb-0 fs-ms text-light opacity-50">{{ __('front.footer.buyer_protection_text') }}</p>
                        </div>
                    </div>
                </div>
                <div class="col-md-3 col-sm-6 my-2">
                    <div class="d-flex">
                        <i class="fa-duotone fa-message text-primary" style="font-size: 2.25rem;"></i>
                        <div class="ps-3">
                            <h6 class="fs-base text-light mb-1">{{ __('front.footer.support') }}</h6>
                            <p class="mb-0 fs-ms text-light opacity-50">{{ __('front.footer.support_text') }}</p>
                        </div>
                    </div>
                </div>
                <div class="col-md-3 col-sm-6 my-2">
                    <div class="d-flex">
                        <i class="fa-duotone fa-credit-card text-primary" style="font-size: 2.25rem;"></i>
                        <div class="ps-3">
                            <h6 class="fs-base text-light mb-1">{{ __('front.footer.secure_shopping') }}</h6>
                            <p class="mb-0 fs-ms text-light opacity-50">{{ __('front.footer.secure_shopping_text') }}</p>
                        </div>
                    </div>
                </div>
            </div>



        </div>
        </div>

        <div class="container">
            <div class="d-md-flex justify-content-between pt-4">
                <div class="pt-2 pb-3 pb-lg-0 fs-sm text-dark text-center text-md-start">
                    <div>© {{ __('front.footer.all_rights_reserved') }} Web by <a class="text-dark" title="Izrada web shopa - B2C ili B2B web trgovina - AG media" href="https://www.agmedia.hr/usluge/izrada-web-shopa/" target="_blank" rel="noopener">AG media</a></div>
                    <div class="mt-1 text-muted" style="font-size: .7rem;">
                        {!! __('front.footer.recaptcha_notice', [
                            'privacy_policy' => '<a class="text-muted text-decoration-underline" href="https://policies.google.com/privacy" target="_blank" rel="noopener">'.__('front.footer.recaptcha_privacy_policy').'</a>',
                            'terms_of_service' => '<a class="text-muted text-decoration-underline" href="https://policies.google.com/terms" target="_blank" rel="noopener">'.__('front.footer.recaptcha_terms_of_service').'</a>',
                        ]) !!}
                    </div>
                </div>
                <div class="widget widget-links widget-light pb-4 text-center text-md-end">
                    <img class="d-inline-block" style="width: 55px;margin-right:3px" src="{{ config('settings.images_domain') }}media/cards/apple_pay.svg" width="55" height="35" alt="ApplePay"/>
                    <img class="d-inline-block" style="width: 55px;margin-right:3px" src="{{ config('settings.images_domain') }}media/cards/google_pay.svg" width="55" height="35" alt="GooglePay"/>
                    <img class="d-inline-block" style="width: 55px;margin-right:3px" src="{{ config('settings.images_domain') }}media/cards/visa.svg" width="55" height="35" alt="Visa"/>
                    <img class="d-inline-block" style="width: 55px;margin-right:3px" src="{{ config('settings.images_domain') }}media/cards/maestro.svg" width="55" height="35" alt="Maestro"/>
                    <img class="d-inline-block" style="width: 55px;margin-right:3px" src="{{ config('settings.images_domain') }}media/cards/mastercard.svg" width="55" height="35" alt="MasterCard"/>
                    <img class="d-inline-block" style="width: 55px;margin-right:3px" src="{{ config('settings.images_domain') }}media/cards/diners.svg" width="55" height="35" alt="Diners"/>


                </div>
            </div>
        </div>
    </div>
</footer>
