@extends('back.layouts.backend')

@section('content')
    <div class="admin-page-hero">
        <div class="content content-full">
            <div class="admin-page-heading">
                <div>
                    <div class="admin-page-kicker"><i class="fa-duotone fa-bell" aria-hidden="true"></i> Marketing</div>
                    <h1 class="admin-page-title">Mobilne obavijesti</h1>
                    <p class="admin-page-description">Simulacija čuva probne poruke u ovoj bazi. Uređaji neće primiti poruku.</p>
                </div>
                <span class="badge badge-info">Simulacija</span>
            </div>
        </div>
    </div>

    <div class="content">
        @include('back.layouts.partials.session')
        @if($errors->any())
            <div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>
        @endif
        <div class="block block-rounded">
            <div class="block-header"><h2 class="block-title">Probna obavijest</h2></div>
            <div class="block-content block-content-full">
                <form method="post" action="{{ route('mobile-push.test') }}">
                    @csrf
                    <input type="hidden" name="request_id" value="{{ $requestId }}">
                    <div class="form-row">
                        <div class="form-group col-md-4">
                            <label for="device_id">Uređaj</label>
                            <select class="form-control" id="device_id" name="device_id" required>
                                <option value="">Odaberite uređaj</option>
                                @foreach($devices as $device)
                                    <option value="{{ $device->id }}">#{{ $device->id }} · kupac #{{ $device->user_id }} · {{ strtoupper($device->locale) }} · {{ $device->environment }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="form-group col-md-4">
                            <label for="kind">Vrsta</label>
                            <select class="form-control" id="kind" name="kind" required>
                                <option value="orders">Narudžba</option>
                                <option value="books">Praćena knjiga</option>
                                <option value="promotions">Promocija knjige</option>
                            </select>
                        </div>
                        <div class="form-group col-md-4">
                            <label for="target_id">ID narudžbe ili knjige</label>
                            <input class="form-control" id="target_id" name="target_id" type="number" min="1" required>
                        </div>
                    </div>
                    <button class="btn btn-primary" type="submit" @if($devices->isEmpty()) disabled @endif>Simuliraj slanje</button>
                </form>
            </div>
        </div>

        <div class="block block-rounded">
            <div class="block-header"><h2 class="block-title">Aktivni uređaji ({{ $devices->total() }})</h2></div>
            <div class="block-content block-content-full">
                <div class="table-responsive">
                    <table class="table table-vcenter">
                        <thead><tr><th>Uređaj</th><th>Kupac</th><th>Jezik</th><th>Narudžbe</th><th>Knjige</th><th>Promocije</th></tr></thead>
                        <tbody>
                            @forelse($devices as $device)
                                <tr>
                                    <td>#{{ $device->id }} · {{ $device->environment }}</td>
                                    <td>#{{ $device->user_id }}</td>
                                    <td>{{ strtoupper($device->locale) }}</td>
                                    <td>{{ ($device->orders ?? true) ? 'Da' : 'Ne' }}</td>
                                    <td>{{ ($device->books ?? true) ? 'Da' : 'Ne' }}</td>
                                    <td>{{ $device->promotions && $device->opted_in_at ? 'Da' : 'Ne' }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="6" class="text-muted">Još nema registriranih uređaja.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                {{ $devices->links() }}
            </div>
        </div>

        <div class="block block-rounded">
            <div class="block-header"><h2 class="block-title">Zadnjih 20 simulacija</h2></div>
            <div class="block-content block-content-full">
                <div class="table-responsive">
                    <table class="table table-vcenter">
                        <thead><tr><th>Vrijeme</th><th>Uređaj</th><th>Poruka</th><th>Odredište</th></tr></thead>
                        <tbody>
                            @forelse($deliveries as $delivery)
                                @php($message = json_decode($delivery->payload))
                                <tr>
                                    <td>{{ $delivery->created_at }}</td>
                                    <td>#{{ $delivery->device_id }}</td>
                                    <td>{{ $message->aps->alert->body }}</td>
                                    <td>{{ $message->target->type === 'book' ? 'Knjiga' : 'Narudžba' }} #{{ $message->target->id }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="4" class="text-muted">Nema probnih poruka.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
@endsection
