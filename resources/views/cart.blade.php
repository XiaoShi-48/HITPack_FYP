@extends('layouts.app')

@push('styles')
    @vite('resources/css/cart.css')
@endpush

@section('content')

<div class="cart-header">
    <div class="cart-title">
        <h2>Shopping Cart</h2>
        <span class="cart-count">{{ count($cartItems) }} {{ count($cartItems) === 1 ? 'item' : 'items' }}</span>
    </div>
    <a href="{{ route('product.index') }}" class="btn-continue">
        <i class="bi bi-arrow-left"></i> Continue Shopping
    </a>
</div>

@if(session('success'))
    <div class="alert-success">
        <i class="bi bi-check-circle"></i> {{ session('success') }}
    </div>
@endif

<div class="cart-layout">

    {{-- Cart Items --}}
    <div class="cart-items-wrapper">

        @if(count($cartItems) === 0)
        <div class="cart-empty">
            <i class="bi bi-cart-x"></i>
            <p>Your cart is empty</p>
            <a href="{{ route('product.index') }}" class="btn-shop">Browse Products</a>
        </div>
        @else

        <div class="cart-items">
            @foreach($cartItems as $item)
            <div class="cart-item">

                {{-- Image --}}
                @if(!empty($item->product->image))
                    <img src="{{ $item->product->image }}" alt="{{ $item->product->name }}" class="item-image">
                @else
                    <div class="item-image item-image-placeholder">📦</div>
                @endif

                {{-- Details --}}
                <div class="item-details">
                    <div class="item-name">{{ $item->product->name }}</div>
                    <div class="item-code">{{ $item->product->code ?? '' }}</div>
                </div>

                {{-- Quantity Control --}}
                <div class="item-center">
                    <div class="qty-control">

                        {{-- Decrease --}}
                        <form action="{{ route('cart.update') }}" method="POST">
                            @csrf
                            <input type="hidden" name="id"       value="{{ $item->id }}">
                            <input type="hidden" name="quantity" value="{{ max(1, $item->quantity - 1) }}">
                            <button type="submit" class="qty-btn minus">
                                <i class="bi bi-dash"></i>
                            </button>
                        </form>

                        <span class="qty-value">{{ $item->quantity }}</span>

                        {{-- Increase --}}
                        <form action="{{ route('cart.update') }}" method="POST">
                            @csrf
                            <input type="hidden" name="id"       value="{{ $item->id }}">
                            <input type="hidden" name="quantity" value="{{ $item->quantity + 1 }}">
                            <button type="submit" class="qty-btn plus">
                                <i class="bi bi-plus"></i>
                            </button>
                        </form>

                    </div>
                    <div class="item-unit-price">RM {{ number_format($item->product->price, 2) }} / unit</div>
                </div>

                {{-- Subtotal + Remove --}}
                <div class="item-right">
                    <div class="item-subtotal">
                        RM {{ number_format($item->product->price * $item->quantity, 2) }}
                    </div>
                    <form action="{{ route('cart.remove') }}" method="POST">
                        @csrf
                        @method('DELETE')
                        <input type="hidden" name="id" value="{{ $item->id }}">
                        <button type="submit" class="btn-remove">
                            <i class="bi bi-trash"></i> Remove
                        </button>
                    </form>
                </div>

            </div>
            @endforeach
        </div>

        {{-- Clear Cart --}}
        <div class="cart-actions">
            <form action="{{ route('cart.clear') }}" method="POST"
                  onsubmit="return confirm('Clear all items from your cart?')">
                @csrf
                @method('DELETE')
                <button type="submit" class="btn-clear">
                    <i class="bi bi-trash3"></i> Clear Cart
                </button>
            </form>
        </div>

        @endif
    </div>

    {{-- Order Summary --}}
    <div class="cart-summary">
        <h3 class="summary-title">Order Summary</h3>

        @php
            // Calculate totals over database objects rather than associative arrays
            $subtotal = collect($cartItems)->sum(fn($item) => $item->product->price * $item->quantity);
            $tax      = $subtotal * 0.08;
            $total    = $subtotal + $tax;
        @endphp

        <div class="summary-rows">
            <div class="summary-row">
                <span>Subtotal</span>
                <span>RM {{ number_format($subtotal, 2) }}</span>
            </div>
            <div class="summary-row">
                <span>SST (8%)</span>
                <span>RM {{ number_format($tax, 2) }}</span>
            </div>
            <div class="summary-divider"></div>
            <div class="summary-row total">
                <span>Total</span>
                <span>RM {{ number_format($total, 2) }}</span>
            </div>
        </div>

        <a href="{{ route('checkout.review') }}" class="btn-checkout">
            Checkout
        </a>

        <div class="summary-note">
            <i class="bi bi-shield-check"></i>
            Secure checkout. Your data is protected.
        </div>
    </div>

</div>

@endsection