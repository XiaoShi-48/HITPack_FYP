@extends('layouts.admin')

@section('content')

<div class="admin-header">
    <div>
        <h1>Settings</h1>
        <p class="muted">Configure system-wide preferences</p>
    </div>
</div>

@if(session('success'))
    <div class="alert alert-success" style="margin: 15px; padding: 10px; border-radius: 4px; background-color: #d1e7dd; color: #0f5132;">
        {{ session('success') }}
    </div>
@endif

<div class="table-card" style="padding: 2rem; max-width: 420px;">
    <form action="{{ route('admin.settings.update') }}" method="POST">
        @csrf
        @method('PUT')

        <label class="form-label">Low Stock Alert Threshold (cartons)</label>
        <input
            type="number"
            class="form-input"
            name="low_stock_threshold"
            id="low_stock_threshold"
            value="{{ $lowStockThreshold }}"
            min="0"
            required>
        <p style="font-size: 0.75rem; color: var(--text-muted); margin-top: 6px;">
            Products with fewer cartons than this will be flagged as "Low" across the dashboard and product list.
        </p>

        <button type="submit" class="btn-primary" style="margin-top: 1.25rem;">Save</button>
    </form>
</div>

<script>
document.getElementById('low_stock_threshold').addEventListener('keydown', function (e) {
    if (e.key === '.' || e.key === ',') {
        e.preventDefault();
    }
});

document.getElementById('low_stock_threshold').addEventListener('paste', function (e) {
    const pasted = (e.clipboardData || window.clipboardData).getData('text');
    if (pasted.includes('.') || pasted.includes(',')) {
        e.preventDefault();
    }
});

document.getElementById('low_stock_threshold').addEventListener('input', function () {
    if (this.value === '') return;
    if (this.value.length > 1 && this.value.charAt(0) === '0') {
        this.value = this.value.replace(/^0+/, '') || '0';
    }
});
</script>

@endsection