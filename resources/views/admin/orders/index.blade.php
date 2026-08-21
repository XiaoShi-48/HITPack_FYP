@extends('layouts.admin')

@section('content')

<div class="products-page-flex">

<div class="card-header">
    <div class="count">{{ $orders->count() }} Orders</div>

    <form action="{{ route('admin.orders.index') }}" method="GET" style="display:flex; gap:8px; align-items:center;">
        <select name="month" class="form-input" style="width:auto;" onchange="this.form.submit()">
            <option value="">All months</option>
            @foreach(range(1, 12) as $m)
                <option value="{{ $m }}" {{ (string) $selectedMonth === (string) $m ? 'selected' : '' }}>
                    {{ \Carbon\Carbon::create()->month($m)->format('F') }}
                </option>
            @endforeach
        </select>

        <select name="year" class="form-input" style="width:auto;" onchange="this.form.submit()">
            <option value="">All years</option>
            @foreach($availableYears as $y)
                <option value="{{ $y }}" {{ (string) $selectedYear === (string) $y ? 'selected' : '' }}>
                    {{ $y }}
                </option>
            @endforeach
        </select>

        @if($selectedMonth || $selectedYear)
            <a href="{{ route('admin.orders.index') }}" class="btn-cancel" style="text-decoration:none; display:inline-block;">Clear</a>
        @endif
    </form>
</div>

@if(session('success'))
    <div class="alert alert-success" style="margin:15px;padding:10px;border-radius:4px;background:#d1e7dd;color:#0f5132;">
        {{ session('success') }}
    </div>
@endif

@if(session('error'))
    <div class="alert alert-danger" style="margin:15px;padding:10px;border-radius:4px;background:#fde8e8;color:#c0392b;">
        {{ session('error') }}
    </div>
@endif

<div class="table-card products-table-scroll">
    <table class="filament-style-table">
        <thead>
            <tr>
                <th>Order</th>
                <th>Customer</th>
                <th>Date</th>
                <th>Items</th>
                <th>Total</th>
                <th>Status</th>
            </tr>
        </thead>
        <tbody>
        @forelse($orders as $order)
            <tr>
                <td>#{{ sprintf('HITPACK-%06d', $order->id) }}</td>
                <td>
                    <div>{{ $order->user->name ?? 'Deleted user' }}</div>
                    <div class="product-code">{{ $order->user->email ?? '—' }}</div>
                </td>
                <td>{{ $order->created_at->format('d M Y, h:i A') }}</td>
                <td>
                    @foreach($order->items as $line)
                        <div class="small">{{ $line->product->name ?? 'Deleted product' }} &times; {{ $line->quantity }}</div>
                    @endforeach
                </td>
                <td>RM {{ number_format($order->total, 2) }}</td>
                <td>
                    @if(empty($allowedTransitions[$order->status]))
                        {{-- Terminal status — fulfillment is done, nothing left to transition to --}}
                        <span class="badge" style="{{ $order->status === 'completed' ? 'background:#d1e7dd;color:#0f5132;' : 'background:#fde8e8;color:#c0392b;' }}">
                            {{ ucfirst($order->status) }}
                        </span>
                    @else
                        <form action="{{ route('admin.orders.updateStatus', $order->id) }}" method="POST">
                            @csrf
                            @method('PUT')
                            <select name="status" class="form-input" onchange="this.form.submit()">
                                <option value="{{ $order->status }}" selected>{{ ucfirst($order->status) }}</option>
                                @foreach($allowedTransitions[$order->status] as $next)
                                    <option value="{{ $next }}">{{ ucfirst($next) }}</option>
                                @endforeach
                            </select>
                        </form>
                    @endif
                </td>
            </tr>
        @empty
            <tr>
                <td colspan="6" class="text-center text-muted" style="padding:30px;">No orders placed yet.</td>
            </tr>
        @endforelse
        </tbody>
    </table>
</div>

</div>

@endsection
