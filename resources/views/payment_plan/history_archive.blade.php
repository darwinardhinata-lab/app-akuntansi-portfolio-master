@extends('layouts.app')

@section('top_bar_left')
    <x-breadcrumb :links="[__('erp.accounting') => '#', __('erp.payment_plan') => route('payment.index'), __('payment_archive.title') => null]" />
@endsection

@section('content')
<div class="container-fluid px-0">
    <h3 class="fw-bold mb-1">{{ __('payment_archive.title') }}</h3>
    <p class="text-muted">{{ __('payment_archive.source', ['count' => $snapshotCount]) }}</p>

    <form action="{{ route('payment.archive') }}" method="GET" class="row g-2 align-items-end mb-3">
        <div class="col-lg-5">
            <label for="archive-search" class="form-label">{{ __('payment_archive.search') }}</label>
            <input id="archive-search" name="search" value="{{ $search }}" maxlength="100" class="form-control" placeholder="{{ __('payment_archive.search_hint') }}">
        </div>
        <div class="col-sm-5 col-lg-2">
            <label for="archive-from" class="form-label">{{ __('payment_archive.from') }}</label>
            <input type="date" id="archive-from" name="from" value="{{ $from }}" class="form-control">
        </div>
        <div class="col-sm-5 col-lg-2">
            <label for="archive-to" class="form-label">{{ __('payment_archive.to') }}</label>
            <input type="date" id="archive-to" name="to" value="{{ $to }}" class="form-control">
        </div>
        <div class="col-auto d-flex gap-2">
            <button class="btn btn-primary" type="submit">{{ __('payment_archive.find') }}</button>
            <a class="btn btn-outline-secondary" href="{{ route('payment.archive') }}">{{ __('payment_archive.reset') }}</a>
        </div>
    </form>

    <div class="table-responsive">
        <table class="table table-sm table-bordered align-middle">
            <thead class="table-light">
                <tr>
                    <th scope="col">{{ __('payment_archive.reference') }}</th>
                    <th scope="col">{{ __('payment_archive.date') }}</th>
                    <th scope="col">COA</th>
                    <th scope="col" class="text-end">{{ __('payment_archive.amount') }}</th>
                    <th scope="col">{{ __('payment_archive.type') }}</th>
                    <th scope="col">{{ __('payment_archive.match') }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse($archive as $row)
                    <tr>
                        <td>{{ $row['reference'] }}
                            @if($row['repetitions'] > 1)
                                <div class="text-muted small">{{ __('payment_archive.repeated', ['count' => $row['repetitions']]) }}</div>
                            @endif
                        </td>
                        <td>{{ $row['date'] ?? '—' }}
                            @if($row['date'])
                                <div class="text-muted small">{{ __('payment_archive.'.($row['paidDate'] ? 'date_paid' : 'date_journal')) }}</div>
                            @endif
                        </td>
                        <td>{{ $row['coa'] }}</td>
                        <td class="text-end">{{ $row['amount'] }}
                            @unless($row['idr'])
                                <div class="text-muted small">{{ __('payment_archive.currency_unknown') }}</div>
                            @endunless
                        </td>
                        <td>{{ __('payment_archive.'.($row['transfer'] ? 'transfer' : 'disbursement')) }}</td>
                        <td>{{ __('payment_archive.matches.'.$row['match']) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="text-center text-muted">{{ __('payment_archive.empty') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <p class="text-muted small">{{ __('payment_archive.result_count', ['count' => $archive->total()]) }}</p>
    {{ $archive->links('pagination::bootstrap-5') }}
</div>
@endsection
