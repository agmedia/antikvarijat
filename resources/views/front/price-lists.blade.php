@extends('front.layouts.app')
@php($isEnglish = \App\Helpers\LocaleHelper::isEnglish())
@section('title', $isEnglish ? 'Price lists' : 'Cjenici')
@section('description', $isEnglish ? 'Daily XML price lists for Antikvarijat Biblos.' : 'Dnevni XML cjenici Antikvarijata Biblos.')
@section('canonical', \App\Helpers\LocaleHelper::route('price-lists.index'))

@section('content')
    <main class="container py-5">
        <h1 class="h3 mb-3">{{ $isEnglish ? 'Price lists' : 'Cjenici' }}</h1>
        <p>{{ $isEnglish ? 'Download our daily webshop price lists in XML format. Prices are in euros and include applicable VAT. The archive covers the last 30 days.' : 'Preuzmite dnevne cjenike webshopa u XML formatu. Cijene su izražene u eurima s uključenim pripadajućim PDV-om. Arhiva obuhvaća posljednjih 30 dana.' }}</p>
        <p class="text-muted fs-sm">{{ $isEnglish ? 'Each price list includes current and anchor prices. Availability and prices may change after publication.' : 'Svaki cjenik sadrži trenutačne i sidrene cijene. Dostupnost i cijene mogu se promijeniti nakon objave.' }}</p>
        @if ($publications->isEmpty())
            <div class="alert alert-info">{{ $isEnglish ? 'The first price list is being prepared.' : 'Prvi cjenik je u pripremi.' }}</div>
        @else
            <div class="table-responsive mt-4">
                <table class="table align-middle">
                    <thead><tr>
                        <th>{{ $isEnglish ? 'Date' : 'Datum' }}</th>
                        <th>{{ $isEnglish ? 'Published' : 'Objavljeno' }}</th>
                        <th>{{ $isEnglish ? 'Products' : 'Artikli' }}</th>
                        <th>{{ $isEnglish ? 'Download' : 'Preuzimanje' }}</th>
                    </tr></thead>
                    <tbody>
                    @foreach ($publications as $publication)
                        <tr>
                            <td>{{ \Carbon\Carbon::parse($publication->publication_date)->format('d.m.Y.') }}</td>
                            <td>{{ \Carbon\Carbon::parse($publication->published_at)->format('d.m.Y. H:i') }}</td>
                            <td>{{ number_format($publication->product_count, 0, ',', '.') }}</td>
                            <td><a class="btn btn-outline-primary btn-sm" href="{{ route('price-lists.download', ['date' => $publication->publication_date]) }}">{{ $isEnglish ? 'Download XML' : 'Preuzmi XML' }}</a></td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </main>
@endsection
