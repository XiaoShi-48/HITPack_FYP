@extends('layouts.app')

@push('styles')
    @vite('resources/css/orders.css')
@endpush

@section('content')

@if(session('payment_success'))
<div id="successOverlay" class="success-overlay">
    <div class="success-card">
        <div class="success-icon-wrap">
            <svg class="checkmark" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 52 52">
                <circle class="checkmark__circle" cx="26" cy="26" r="25" fill="none"/>
                <path class="checkmark__check" fill="none" d="M14.1 27.2l7.1 7.2 16.7-16.8"/>
            </svg>
        </div>
        <h3 class="success-title">Order Placed Successfully!</h3>
        <p class="success-text">Thank you for your purchase. Your sustainable eco-packaging items are being prepared.</p>
        <button onclick="closeSuccessOverlay()" class="success-btn-close">View Order History</button>
    </div>
</div>
@endif

<div class="container py-5">
    <div class="row justify-content-center">
        <div class="col-md-8">
            <div class="orders-top-bar">
                <a href="{{ route('product.index') }}" class="btn-continue">
                    <i class="bi bi-arrow-left"></i> Continue Shopping
                </a>
            </div>
            <div class="orders-card">
                <div class="orders-card-header">
                    <h5 class="card-title mb-0 d-flex align-items-center gap-2">
                        Order History
                    </h5>
                </div>

                @if($orders->isEmpty())
                <div class="card-body p-4 text-center text-muted py-5">
                    <h5 class="mt-3 text-dark">No orders found</h5>
                    <p class="small">You haven't placed any sustainable packaging orders yet.</p>
                </div>
                @else
                <div class="card-body p-0">
                    @foreach($orders as $order)
                    <div class="border-bottom">
                        <div class="p-4 clickable-order-header d-flex justify-content-between align-items-center"
                             onclick="toggleOrderDetails({{ $order->id }})"
                             role="button"
                             aria-expanded="false"
                             id="orderHeader-{{ $order->id }}">
                            <div>
                                <strong class="text-dark">Order #{{ sprintf('HITPACK-%06d', $order->id) }}</strong>
                                <div class="text-muted small mt-1">Total: <strong>RM {{ number_format($order->total, 2) }}</strong></div>
                            </div>
                            <div class="text-end d-flex align-items-center gap-3">
                                <span class="text-muted small">{{ $order->created_at->format('d M Y, h:i A') }}</span>
                                <i class="bi bi-chevron-down text-muted" id="icon-{{ $order->id }}"></i>
                            </div>
                        </div>

                        <div id="details-{{ $order->id }}" class="details-wrapper p-4 border-top d-none">
                            <h6 class="small text-uppercase fw-bold text-muted mb-3">Items Ordered</h6>
                            @foreach($order->items as $line)
                            <div class="d-flex justify-content-between small text-muted mb-2">
                                <span>{{ $line->product->name }} &times; {{ $line->quantity }}</span>
                                <span>RM {{ number_format($line->price * $line->quantity, 2) }}</span>
                            </div>
                            @endforeach
                            
                            <hr class="my-3 text-muted opacity-25">
                            
                            <div class="d-flex justify-content-between fw-bold text-dark">
                                <span>Grand Total</span>
                                <span>RM {{ number_format($order->total, 2) }}</span>
                            </div>
                        </div>
                    </div>
                    @endforeach
                </div>
                @endif
            </div>
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script>
    function closeSuccessOverlay() {
        document.getElementById('successOverlay').style.display = 'none';
    }

    function toggleOrderDetails(orderId) {
        const targetTray = document.getElementById(`details-${orderId}`);
        const targetHeader = document.getElementById(`orderHeader-${orderId}`);
        const targetIcon = document.getElementById(`icon-${orderId}`);
        
        // Check if the clicked item is already open
        const isAlreadyOpen = !targetTray.classList.contains('d-none');

        // 2. Loop through and completely clear the states of EVERY row
        document.querySelectorAll('[id^="details-"]').forEach(tray => {
            tray.classList.add('d-none');
        });
        
        document.querySelectorAll('[id^="orderHeader-"]').forEach(header => {
            header.setAttribute('aria-expanded', 'false');
            // Remove the active background class from the header wrapper parent row
            header.parentElement.style.backgroundColor = 'transparent';
        });
        
        document.querySelectorAll('[id^="icon-"]').forEach(icon => {
            icon.className = 'bi bi-chevron-down text-muted';
        });

        // If the clicked item was closed, open it and change its background
        if (!isAlreadyOpen) {
            targetTray.classList.remove('d-none');
            targetHeader.setAttribute('aria-expanded', 'true');
            if (targetIcon) targetIcon.className = 'bi bi-chevron-up text-muted';
            
            // Apply a soft tint to the entire open order block container
            targetHeader.parentElement.style.backgroundColor = '#f4f7f5';
        }
    }
</script>
@endpush