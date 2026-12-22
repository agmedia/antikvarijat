@extends('back.layouts.backend')

@section('content')
    <div class="admin-page-hero">
        <div class="content content-full">
            <div class="admin-page-heading">
                <div>
                    <div class="admin-page-kicker"><i class="fa-duotone fa-mobile-screen" aria-hidden="true"></i> Marketing</div>
                    <h1 class="admin-page-title">Mobilni banneri</h1>
                    <p class="admin-page-description">Aplikacija prikazuje uključene bannere u zadanom razdoblju, počevši od najmanjeg rednog broja. Ako se knjiga rasproda ili članak više nije objavljen, pripadajući banner se skriva.</p>
                </div>
                <a class="btn btn-primary" href="{{ route('mobile-banners.create') }}">Novi banner</a>
            </div>
        </div>
    </div>

    <div class="content">
        @include('back.layouts.partials.session')
        <div class="block block-rounded">
            <div class="block-content">
                <div class="table-responsive">
                    <table class="table table-vcenter">
                        <thead>
                            <tr><th>Redoslijed</th><th>Naslov</th><th>Odredište</th><th>Raspored</th><th>Prikazivanje</th><th></th></tr>
                        </thead>
                        <tbody>
                            @forelse($banners as $banner)
                                <tr>
                                    <td>{{ $banner->sort_order }}</td>
                                    <td>
                                        <a href="{{ route('mobile-banners.edit', $banner) }}">{{ $banner->title }}</a>
                                        <div class="text-muted">{{ $banner->title_en ?: 'Bez engleskog naslova' }}</div>
                                    </td>
                                    <td>{{ $banner->category_path ?: ($banner->book_id ? 'Knjiga #'.$banner->book_id : 'Članak #'.$banner->post_id) }}</td>
                                    <td>
                                        {{ optional($banner->starts_at)->format('d.m.Y. H:i') ?: 'Odmah' }}
                                        <br>{{ optional($banner->ends_at)->format('d.m.Y. H:i') ?: 'Bez završetka' }}
                                    </td>
                                    <td>
                                        @if(!$banner->active)
                                            Isključeno
                                        @elseif($banner->ends_at && $banner->ends_at->lte(now()))
                                            Završeno
                                        @elseif($banner->starts_at && $banner->starts_at->isFuture())
                                            Zakazano
                                        @else
                                            <span class="badge badge-success">Uključeno</span>
                                        @endif
                                    </td>
                                    <td class="text-right text-nowrap">
                                        <a class="btn btn-sm btn-alt-primary" href="{{ route('mobile-banners.edit', $banner) }}">Uredi</a>
                                        <form method="post" class="d-inline" action="{{ route('mobile-banners.destroy', $banner) }}"
                                              onsubmit="return confirm('Želite li trajno obrisati ovaj banner?')">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="btn btn-sm btn-alt-danger">Obriši</button>
                                        </form>
                                    </td>
                                </tr>
                            @empty
                                <tr><td class="text-center text-muted py-5" colspan="6">Još nema mobilnih bannera.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                {{ $banners->links() }}
            </div>
        </div>
    </div>
@endsection
