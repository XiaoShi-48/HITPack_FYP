@extends('layouts.app')

@section('content')

<section class="container py-5">
    <div class="row justify-content-center">
        <div class="col-lg-8 text-center mb-5">
            <h1 style="color: var(--green-dark); font-weight: 600;">Shipping</h1>
            <p class="text-muted mt-3">
                We deliver across Malaysia at a flat rate — no surprise fees, no per-item shipping cost.
            </p>
        </div>
    </div>

    <div class="row g-4 justify-content-center">
        <div class="col-md-5 text-center">
            <i class="bi bi-truck fs-1" style="color: var(--green-mid);"></i>
            <h5 class="mt-3">Peninsular Malaysia</h5>
            <p class="text-muted">
                Flat delivery fee of <strong>RM10</strong> per order.
            </p>
        </div>
        <div class="col-md-5 text-center">
            <i class="bi bi-airplane fs-1" style="color: var(--green-mid);"></i>
            <h5 class="mt-3">East Malaysia</h5>
            <p class="text-muted">
                Flat delivery fee of <strong>RM20</strong> per order for Sabah, Sarawak, and Labuan.
            </p>
        </div>
    </div>

    <div class="row justify-content-center mt-4">
        <div class="col-lg-8 text-center">
            <p class="text-muted">
                Delivery fees are calculated automatically at checkout based on your saved delivery address.
                Have a question about your order's delivery? Ask the chat assistant on any page.
            </p>
        </div>
    </div>
</section>

@endsection
