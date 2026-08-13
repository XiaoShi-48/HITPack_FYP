@extends('layouts.admin')

@section('content')

<div class="products-page-flex">

<div class="card-header">
    <div class="count">{{ $products->count() }} Products</div>
    <button onclick="openModal('create')" class="btn-add">Add Product</button>
</div>

@if(session('success'))
    <div class="alert alert-success" style="margin:15px;padding:10px;border-radius:4px;background:#d1e7dd;color:#0f5132;">
        {{ session('success') }}
    </div>
@endif

<div class="table-card products-table-scroll">
    <table class="filament-style-table">
        <thead>
            <tr>
                <th>Product</th>
                <th>Category</th>
                <th>Price</th>
                <th>Size</th>
                <th>Stock Amount</th>
                <th class="th-actions">Actions</th>
            </tr>
        </thead>
        <tbody>
        @foreach($products as $product)
            <tr>
                <td>
                    <div class="td-product">
                        <img src="{{ $product->image ?? asset('images/placeholder.png') }}"
                             class="product-thumb">
                        <div>
                            <div class="product-name">{{ $product->name }}</div>
                            <div class="product-code">#{{ $product->code }}</div>
                        </div>
                    </div>
                </td>

                <td><span class="badge">{{ $product->category }}</span></td>
                <td>RM {{ number_format($product->price, 2) }}</td>
                <td>{{ $product->pcs_per_ctn }} pcs/ctn</td>
                <td>
                    {{ $product->stock_quantity }} ctn
                    <span class="stock-cartons">
                        ({{ $product->stock_quantity * $product->pcs_per_ctn }} pcs)
                    </span>

                    @if($product->stock_quantity < $lowStockThreshold)
                        <span class="badge" style="background:#fde8e8;color:#c0392b;">
                            Low
                        </span>
                    @endif
                </td>

                <td class="actions-cell">
                    <button
                        onclick="openModal('edit', this)"
                        data-id="{{ $product->id }}"
                        data-product='@json($product, JSON_HEX_APOS | JSON_HEX_QUOT)'
                        class="icon-btn edit">
                        <i class="bi bi-pencil"></i>
                    </button>

                    <form action="{{ route('admin.products.destroy',$product->id) }}"
                          method="POST" style="display:inline">
                        @csrf
                        @method('DELETE')
                        <button class="icon-btn delete"
                            onclick="return confirm('Delete {{ $product->name }}?')">
                            <i class="bi bi-trash"></i>
                        </button>
                    </form>
                </td>
            </tr>
        @endforeach
        </tbody>
    </table>
</div>

</div>

@include('admin.products._modal')

@vite(['resources/js/admin/products.js'])
@endsection