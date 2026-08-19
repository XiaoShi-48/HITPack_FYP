@extends('layouts.app')

@section('content')

<section class="container py-5">
    <div class="row justify-content-center">
        <div class="col-lg-8 text-center mb-5">
            <h1 style="color: var(--green-dark); font-weight: 600;">About HITPack</h1>
            <p class="text-muted mt-3">
                HITPack is an online packaging supplier dedicated to helping businesses move away from
                conventional plastic. We supply biodegradable and compostable packaging — cups, containers,
                utensils, carry bags, and trays — made from materials like bagasse, corn starch, kraft paper,
                and PLA, sourced for cafés, restaurants, and retailers across Malaysia.
            </p>
        </div>
    </div>

    <div class="row g-4 justify-content-center">
        <div class="col-md-4 text-center">
            <i class="bi bi-bullseye fs-1" style="color: var(--green-mid);"></i>
            <h5 class="mt-3">Our Mission</h5>
            <p class="text-muted">
                Make eco-friendly packaging the easy, affordable default for every business, not the
                expensive exception.
            </p>
        </div>
        <div class="col-md-4 text-center">
            <i class="bi bi-people-fill fs-1" style="color: var(--green-mid);"></i>
            <h5 class="mt-3">Who We Serve</h5>
            <p class="text-muted">
                Cafés, restaurants, retailers, and event businesses of all sizes, from a single stall to
                bulk wholesale orders.
            </p>
        </div>
        <div class="col-md-4 text-center">
            <i class="bi bi-robot fs-1" style="color: var(--green-mid);"></i>
            <h5 class="mt-3">Smarter Shopping</h5>
            <p class="text-muted">
                Our AI assistant helps you find the right packaging for your specific business needs,
                not just a generic catalogue search.
            </p>
        </div>
    </div>
</section>

@endsection
