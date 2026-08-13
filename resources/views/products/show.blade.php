@extends('layouts.app')

@push('styles')
    @vite('resources/css/productDetail.css')
@endpush

@section('content')

<div class="pd-breadcrumb">
    <a href="/product">Products</a>
    <span class="pd-sep">›</span>
    @if(!empty($product['category']))
        <span>{{ $product['category'] }}</span>
        <span class="pd-sep">›</span>
    @endif
    <span class="pd-current">{{ $product['name'] }}</span>
</div>

<div class="pd-wrap">

    {{-- LEFT: Image --}}
    <div class="pd-image-col">
        <div class="pd-image-box">
            @if(!empty($product['image']))
                <img src="{{ $product['image'] }}"
                     alt="{{ $product['name'] }}"
                     class="pd-image">
            @else
                <div class="pd-image-placeholder">📦</div>
            @endif
        </div>
    </div>

    {{-- RIGHT: Info --}}
    <div class="pd-info-col">

        @if(!empty($product['code']))
            <div class="pd-code">{{ $product['code'] }}</div>
        @endif

        <h1 class="pd-name">{{ $product['name'] }}</h1>

        <div class="pd-price">RM {{ number_format($product['price'], 2) }}</div>

        @if(!empty($product['pcs_per_ctn']))
            <div class="pd-ctn">
                <i class="bi bi-box-seam"></i>
                {{ $product['pcs_per_ctn'] }} pcs / carton
            </div>
        @endif

        @php
            $stock = $product['stock_quantity'] ?? 0;
        @endphp

        @if(!empty($product['description']))
            <p class="pd-desc">{{ $product['description'] }}</p>
        @else
            <p class="pd-desc pd-desc-empty">No description available.</p>
        @endif

        <div class="pd-divider"></div>

        {{-- Add to Cart with quantity --}}
        @php
    $cart   = session()->get('cart', []);
    $inCart = isset($cart[$product['id']]);
@endphp


@if($stock <= 0)

    <div class="pd-disabled-cart">
        <button type="button" class="pd-btn-cart disabled" disabled>
            <i class="bi bi-cart-x"></i>
            Out of Stock
        </button>

        <p class="pd-stock-message">
            This item is temporarily unavailable. Please check back later.
        </p>
    </div>

@else
    @if($inCart)
        <div class="pd-incart">
            <i class="bi bi-cart-check-fill"></i> This item is already in your cart.
        </div>
    @endif

    <form action="{{ route('cart.add') }}" method="POST" class="pd-cart-form">
        @csrf

        <input type="hidden" name="id" value="{{ $product['id'] }}">
        <input type="hidden" name="name" value="{{ $product['name'] }}">
        <input type="hidden" name="code" value="{{ $product['code'] ?? '' }}">
        <input type="hidden" name="category" value="{{ $product['category'] ?? '' }}">
        <input type="hidden" name="price" value="{{ $product['price'] }}">
        <input type="hidden" name="image" value="{{ $product['image'] ?? '' }}">

        <div class="pd-qty-row">
            <label class="pd-qty-label"> Quantity </label>
            <div class="pd-qty-ctrl">
                <button type="button" class="pd-qty-btn" id="qtyMinus">
                    −
                </button>

                <input type="number" name="quantity" id="qtyInput" class="pd-qty-input" value="1" min="1" max="{{ $stock }}">
                
                <button type="button" class="pd-qty-btn" id="qtyPlus">
                    +
                </button>
            </div>

            <small class="pd-stock-hint">
                Maximum {{ $stock }} available
            </small>
        </div>

        <div class="pd-actions">
            @guest
                <button type="button" onclick="openLoginModal()" class="pd-btn-cart">
                    <i class="bi bi-cart-plus"></i> Add to Cart
                </button>

            @else
                <button type="submit" class="pd-btn-cart">
                    <i class="bi bi-cart-plus"></i>
                    {{ $inCart ? 'Add More to Cart' : 'Add to Cart' }}
                </button>
            @endguest
        </div>
    </form>
@endif

        <div class="pd-meta">
            <div class="pd-meta-item">
                <i class="bi bi-recycle"></i> 100% Biodegradable
            </div>
            <div class="pd-meta-item">
                <i class="bi bi-patch-check"></i> Food-Safe Certified
            </div>
            <div class="pd-meta-item">
                <i class="bi bi-truck"></i> Fast Delivery Malaysia
            </div>
        </div>

    </div>
</div>

@endsection

@push('scripts')
<script>
    const input = document.getElementById('qtyInput');
    const plusBtn = document.getElementById('qtyPlus');
    const minusBtn = document.getElementById('qtyMinus');

    if(input && plusBtn && minusBtn){
        plusBtn.addEventListener('click', () => {
            let current = parseInt(input.value || 1);
            let max = parseInt(input.max);

            if(current < max){
                input.value = current + 1;
            }
        });

        minusBtn.addEventListener('click', () =>{
            let current = parseInt(input.value || 1);
            if (current > 1){
                input.value = current - 1;
            }
        });

        input.addEventListener('input', () =>{
            let max = parseInt(input.max);
            let value = parseInt(input.value);

            if (value > max){
                input.value = max;
            }

            if (value < 1 || isNaN(value)){
                input.value = 1;
            }
        });
    }
</script>
@endpush