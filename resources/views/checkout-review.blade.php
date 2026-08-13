@extends('layouts.app')

@push('styles')
    @vite('resources/css/checkout-review.css')
@endpush

@section('content')
<div class="container py-5">
    <div class="row justify-content-center">
        <div class="col-md-8">

            @if(session('error'))
                <div class="alert-error">
                    <i class="bi bi-exclamation-circle"></i> {{ session('error') }}
                </div>
            @endif

            <a href="{{ route('cart.index') }}" class="btn-continue">
                <i class="bi bi-arrow-left"></i> Back to Cart
            </a>

            <div class="orders-card mt-3">
                <div class="orders-card-header">
                    <h5 class="card-title mb-0 d-flex align-items-center gap-2">
                        Review Your Order
                    </h5>
                </div>

                <div class="card-body p-4">

                    {{-- Delivery Info --}}
                    <div class="mb-4">
                    <h6 class="fw-bold text-dark mb-2">Delivering To</h6>
                    <div class="delivery-box">

                        <div class="delivery-info">
                            <div class="fw-bold text-dark" id="display-name">{{ Auth::user()->name }}</div>
                            <div class="text-muted small" id="display-address">{{ Auth::user()->home_address ?? 'No address provided.' }}</div>
                            <div class="text-muted small" id="display-phone">{{ Auth::user()->phone ?? 'No phone number provided.' }}</div>
                        </div>

                        <div class="delivery-actions">
                            <button type="button" class="btn-edit" data-bs-toggle="modal" data-bs-target="#editProfileModal">
                                <i class="bi bi-pencil"></i> Edit
                            </button>
                        </div>

                    </div>
                </div>
                <hr class="account-divider">

                {{-- Edit Delivery Details Pop-Up Modal --}}
                <div class="modal fade" id="editProfileModal" tabindex="-1" aria-labelledby="editProfileModalLabel" aria-hidden="true">
                <div class="modal-dialog modal-dialog-centered">
                    <div class="modal-content">
                        <div class="modal-header custom-modal-header">
                            <h5 class="modal-title" id="editProfileModalLabel">
                                Update Delivery Details
                            </h5>

                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>

                        <form action="{{ route('profile.update') }}" method="POST">
                            @csrf
                            @method('PUT')

                            <div class="modal-body custom-modal-body">

                                <div class="form-group">
                                    <label for="modal-input-name" class="form-label-custom">
                                        Full Name
                                    </label>
                                    <input type="text" class="form-control" id="modal-input-name" name="name" value="{{ Auth::user()->name }}" required>
                                </div>

                                <input type="hidden" name="email" value="{{ Auth::user()->email }}">

                                <div class="form-group">
                                    <label for="modal-input-phone" class="form-label-custom">
                                        Phone Number
                                    </label>
                                    <input type="text" class="form-control" id="modal-input-phone" name="phone" value="{{ Auth::user()->phone }}" required>
                                </div>

                                <div class="form-group">
                                    <label for="modal-input-address" class="form-label-custom">
                                        Delivery Address
                                    </label>
                                    <textarea class="form-control" id="modal-input-address" name="home_address" rows="3" required>{{ Auth::user()->home_address }}</textarea>
                                </div>

                            </div>

                            <div class="modal-footer custom-modal-footer">
                                <button type="button" class="btn btn-light" data-bs-dismiss="modal">
                                    Cancel
                                </button>

                                <button type="submit" class="btn btn-success btn-save">
                                    Save Details
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>

                    {{-- Items --}}
                    <h6 class="fw-bold text-dark mb-3 mt-4">Items ({{ count($cartItems) }})</h6>
                    <div class="review-items mb-4">
                        @foreach($cartItems as $item)
                        <div class="review-item">
                            <div>
                                <div class="fw-semibold">{{ $item->product->name }}</div>
                                <div class="text-muted small">Qty: {{ $item->quantity }} × RM {{ number_format($item->product->price, 2) }}</div>
                            </div>
                            <div class="fw-semibold">RM {{ number_format($item->product->price * $item->quantity, 2) }}</div>
                        </div>
                        @endforeach
                    </div>

                    <hr class="account-divider">

                    {{-- Totals --}}
                    <div class="review-totals mt-4">
                        <div class="review-total-row">
                            <span>Subtotal</span>
                            <span>RM {{ number_format($subtotal, 2) }}</span>
                        </div>
                        <div class="review-total-row">
                            <span>SST (8%)</span>
                            <span>RM {{ number_format($tax, 2) }}</span>
                        </div>
                        <div class="review-total-row">
                            <span>Delivery Charge</span>
                            <span>RM {{ number_format($deliveryCharge, 2) }}</span>
                        </div>
                        <div class="review-total-row grand-total">
                            <span>Total</span>
                            <span>RM {{ number_format($total, 2) }}</span>
                        </div>
                    </div>

                    <form action="{{ route('checkout.process') }}" method="POST" class="mt-4">
                        @csrf
                        <button type="submit" class="btn-checkout w-100">
                            <i class="bi bi-check-circle"></i> Confirm Order
                        </button>
                    </form>

                </div>
            </div>
        </div>
    </div>
</div>
@endsection