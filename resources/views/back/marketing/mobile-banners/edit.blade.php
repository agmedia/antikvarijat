@extends('back.layouts.backend')

@section('content')
    <div class="content content-full">
        <div class="admin-page-heading mb-4">
            <h1 class="admin-page-title">{{ $banner->exists ? 'Uredi banner' : 'Novi mobilni banner' }}</h1>
            <a href="{{ route('mobile-banners.index') }}">Svi mobilni banneri</a>
        </div>
        @include('back.layouts.partials.session')
        <form method="post" action="{{ $banner->exists ? route('mobile-banners.update', $banner) : route('mobile-banners.store') }}">
            @csrf
            @if($banner->exists)
                @method('PATCH')
            @endif
            <div class="row">
                @foreach(['' => 'Hrvatski', '_en' => 'Engleski'] as $suffix => $language)
                    <div class="col-lg-6">
                        <div class="block block-rounded">
                            <div class="block-header block-header-default"><h2 class="block-title">{{ $language }}</h2></div>
                            <div class="block-content block-content-full">
                                @foreach(['title' => 'Naslov', 'subtitle' => 'Podnaslov', 'image_url' => 'Adresa slike'] as $field => $label)
                                    @php($name = $field . $suffix)
                                    <div class="form-group">
                                        <label for="{{ $name }}">{{ $label }}</label>
                                        <input id="{{ $name }}" name="{{ $name }}" type="text" class="form-control"
                                               maxlength="{{ $field === 'image_url' ? 2048 : ($field === 'title' ? 191 : 255) }}"
                                               value="{{ old($name, $banner->{$name}) }}"
                                               @if(!$suffix && $field !== 'subtitle') required @endif>
                                    </div>
                                @endforeach
                                <small class="text-muted">
                                    {{ $suffix ? 'Za prazna polja aplikacija koristi hrvatsku inačicu.' : 'Unesite HTTPS adresu slike ili postojeću putanju poput media/img/banner.webp.' }}
                                </small>
                            </div>
                        </div>
                    </div>
                @endforeach
            </div>
            <div class="block block-rounded">
                <div class="block-header block-header-default"><h2 class="block-title">Odredište</h2></div>
                <div class="block-content">
                    <p>Ispunite samo jedno od sljedeća tri polja.</p>
                    <div class="form-row">
                        <div class="form-group col-lg-6">
                            <label for="category_path">Kategorija</label>
                            <select class="form-control" id="category_path" name="category_path">
                                <option value="">Bez kategorije</option>
                                @foreach($categories as $path => $label)
                                    <option value="{{ $path }}" @if(old('category_path', $banner->category_path) === $path) selected @endif>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        @foreach(['book_id' => 'ID knjige', 'post_id' => 'ID članka na blogu'] as $name => $label)
                            <div class="form-group col-lg-3">
                                <label for="{{ $name }}">{{ $label }}</label>
                                <input type="number" min="1" class="form-control" id="{{ $name }}" name="{{ $name }}" value="{{ old($name, $banner->{$name}) }}">
                            </div>
                        @endforeach
                    </div>
                </div>
            </div>
            <div class="block block-rounded">
                <div class="block-header block-header-default"><h2 class="block-title">Raspored prikazivanja</h2></div>
                <div class="block-content block-content-full">
                    <p>Vrijeme se unosi za Zagreb. Prazan početak znači da se banner može prikazati odmah, a prazan završetak da ostaje do isključivanja.</p>
                    <div class="form-row">
                        @foreach(['starts_at' => 'Početak', 'ends_at' => 'Završetak'] as $name => $label)
                            <div class="form-group col-lg-4">
                                <label for="{{ $name }}">{{ $label }}</label>
                                <input class="form-control" type="datetime-local" id="{{ $name }}" name="{{ $name }}"
                                       value="{{ old($name, optional($banner->{$name})->format('Y-m-d\\TH:i')) }}">
                            </div>
                        @endforeach
                        <div class="form-group col-lg-4">
                            <label for="sort_order">Redoslijed</label>
                            <input class="form-control" type="number" id="sort_order" name="sort_order" min="0" max="1000000" required value="{{ old('sort_order', $banner->sort_order ?? 0) }}">
                        </div>
                    </div>
                    <input type="hidden" name="active" value="0">
                    <label class="mb-0"><input type="checkbox" name="active" value="1" @if(old('active', $banner->active)) checked @endif> Uključi prikazivanje</label>
                </div>
            </div>
            <button type="submit" class="btn btn-primary">Spremi banner</button>
            <a class="btn btn-secondary" href="{{ route('mobile-banners.index') }}">Odustani</a>
        </form>
    </div>
@endsection
