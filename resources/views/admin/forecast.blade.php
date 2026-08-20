@extends('layouts.admin')

@php
    // Last two months of the window, regardless of how many months it spans.
    $latestMonth = $months[count($months) - 1] ?? '';
    $prevMonth = $months[count($months) - 2] ?? '';
@endphp

@section('content')

<div class="admin-header">
    <div>
        <h1>Sales Forecast</h1>
        <p class="muted">Projected trend &mdash; based on synthetic order volume over the real product catalog, since real order history ({{ $totalOrders ?? 0 }} orders) is too limited to forecast from meaningfully.</p>
    </div>
</div>

<div class="dashboard-grid">

    <div class="stat-card full-width" style="background: var(--primary-light); border-color: var(--primary);">
        <h3 style="display:flex; align-items:center; gap:8px;">
            <svg width="18" height="18" viewBox="0 0 20 20" fill="none" stroke="var(--primary)" stroke-width="1.8"><path d="M2 15 L7 9 L11 12 L18 4" stroke-linecap="round" stroke-linejoin="round"/><path d="M13 4 L18 4 L18 9" stroke-linecap="round" stroke-linejoin="round"/></svg>
            Predicted Best-Selling Product &mdash; {{ $latestMonth }}
        </h3>
        @if($products->isNotEmpty())
            @php $top = $products[0]; @endphp
            <p style="margin: 6px 0 12px; font-size: 1.05rem;">
                <strong>{{ $top['name'] }}</strong> ({{ $top['category'] }})
                &mdash; {{ $top[$latestMonth] }} cartons
                <span style="color: {{ $top['trend'] > 0 ? '#15803d' : ($top['trend'] < 0 ? '#b91c1c' : '#6b7280') }}; font-weight: 600; font-size: 0.85rem;">
                    {{ $top['trend'] > 0 ? '▲' : ($top['trend'] < 0 ? '▼' : '—') }} {{ abs($top['trend']) }}% vs. {{ $prevMonth }}
                </span>
            </p>
            <div class="table-card">
                <table class="filament-style-table">
                    <thead>
                        <tr>
                            <th>Product</th>
                            @foreach($months as $m)<th>{{ $m }} (cartons)</th>@endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($products as $row)
                            <tr>
                                <td>{{ $row['name'] }}</td>
                                @foreach($months as $m)<td>{{ $row[$m] }}</td>@endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>

    <div class="stat-card full-width" style="background: var(--primary-light); border-color: var(--primary);">
        <h3 style="display:flex; align-items:center; gap:8px;">
            <svg width="18" height="18" viewBox="0 0 20 20" fill="none" stroke="var(--primary)" stroke-width="1.8"><path d="M2 15 L7 9 L11 12 L18 4" stroke-linecap="round" stroke-linejoin="round"/><path d="M13 4 L18 4 L18 9" stroke-linecap="round" stroke-linejoin="round"/></svg>
            Predicted Best-Selling Category &mdash; {{ $latestMonth }}
        </h3>
        @if($categories->isNotEmpty())
            @php $topCat = $categories[0]; @endphp
            <p style="margin: 6px 0 12px; font-size: 1.05rem;">
                <strong>{{ $topCat['category'] }}</strong>
                &mdash; {{ $topCat[$latestMonth] }} cartons
                <span style="color: {{ $topCat['trend'] > 0 ? '#15803d' : ($topCat['trend'] < 0 ? '#b91c1c' : '#6b7280') }}; font-weight: 600; font-size: 0.85rem;">
                    {{ $topCat['trend'] > 0 ? '▲' : ($topCat['trend'] < 0 ? '▼' : '—') }} {{ abs($topCat['trend']) }}% vs. {{ $prevMonth }}
                </span>
            </p>
            <div class="table-card">
                <table class="filament-style-table">
                    <thead>
                        <tr>
                            <th>Category</th>
                            @foreach($months as $m)<th>{{ $m }} (cartons)</th>@endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($categories as $row)
                            <tr>
                                <td>{{ $row['category'] }}</td>
                                @foreach($months as $m)<td>{{ $row[$m] }}</td>@endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>

</div>

@endsection
