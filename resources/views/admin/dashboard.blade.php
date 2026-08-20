@extends('layouts.admin')

@section('content')

<div class="admin-header">
    <div>
        <h1>Dashboard</h1>
        <p class="muted">Overview of your system performance</p>
    </div>
</div>

{{-- KPI ROW (Fully aligned with UC09 Requirements) --}}
<p class="muted" style="margin: -0.5rem 0 0.75rem; font-size: 0.8rem;">Orders, revenue, and quantity are all-time totals since launch; stock levels reflect current inventory.</p>
<div class="stats-row">
    <div class="kpi-card">
        <div class="kpi-label">Total Orders</div>
        <div class="kpi-value">{{ $totalOrders ?? 0 }}</div>
    </div>

    <div class="kpi-card">
        <div class="kpi-label">Revenue</div>
        <div class="kpi-value">RM {{ number_format($totalRevenue ?? 0, 2) }}</div>
    </div>

    <div class="kpi-card">
        <div class="kpi-label">Order Quantity (Items Sold)</div>
        <div class="kpi-value">{{ $orderQuantity ?? 0 }}</div>
    </div>

    <div class="kpi-card">
        <div class="kpi-label">Low Stock Items</div>
        <div class="kpi-value">{{ $lowStockCount ?? 0 }}</div>
    </div>
</div>

{{-- CHART GRID --}}
<div class="dashboard-grid">

    {{-- 1. Inventory Chart Panel (Displays if product stock exists) --}}
    <div class="stat-card">
        <h3>Inventory by Category</h3>
        <div class="chart-wrapper">
            @if(count($invValues) > 0 && $invValues->sum() > 0)
                <canvas id="inventoryChart"></canvas>
            @else
                <div class="empty-placeholder-text" style="text-align: center; padding-top: 60px; color: #888;">
                    <p>No Active Product Inventory.</p>
                </div>
            @endif
        </div>
    </div>

    {{-- 2. Category Sales Panel (Displays clear alternative if no data exists) --}}
    <div class="stat-card">
        <h3>Revenue by Category</h3>
        <div class="chart-wrapper">
            @if($totalOrders > 0)
                <canvas id="categorySalesChart"></canvas>
            @else
                <div class="empty-placeholder-text" style="text-align: center; padding-top: 50px; color: #888;">
                    <p style="margin-top: 10px; font-weight: 500;">No Active Sales Records</p>
                </div>
            @endif
        </div>
    </div>

    {{-- 3. Monthly Trend Panel --}}
    <div class="stat-card full-width">
        <h3>Monthly Revenue Trend</h3>
        <div class="chart-wrapper large">
            @if($totalOrders > 0)
                <canvas id="monthlyChart"></canvas>
            @else
                <div class="empty-placeholder-text" style="text-align: center; padding-top: 100px; color: #888;">
                    <p>No monthly revenue trend data available yet.</p>
                </div>
            @endif
        </div>
    </div>

</div>

@endsection

@push('page-scripts')
<script>
    const commonOptions = {
        responsive: true,
        maintainAspectRatio: false,
        resizeDelay: 100,
        plugins: {
            legend: {
                position: window.innerWidth < 768 ? 'bottom' : 'right'
            }
        }
    };

    // Render Inventory Pie Chart conditionally
    @if(count($invValues) > 0 && $invValues->sum() > 0)
        const inventoryCtx = document.getElementById('inventoryChart');
        window.inventoryChart = new Chart(inventoryCtx, {
            type: 'pie',
            data: {
                labels: @json($invLabels),
                datasets: [{
                    data: @json($invValues),
                    backgroundColor: ['#1c3d28', '#3d6349', '#6b8e76', '#a8c5a0']
                }]
            },
            options: commonOptions
        });
    @endif

    // Render Sales-dependent Graphs conditionally
    @if($totalOrders > 0)
        const categorySalesCtx = document.getElementById('categorySalesChart');
        const monthlyCtx = document.getElementById('monthlyChart');

        window.salesChart = new Chart(categorySalesCtx, {
            type: 'bar',
            data: {
                labels: @json($catLabels),
                datasets: [{
                    label: 'Revenue',
                    data: @json($catValues),
                    backgroundColor: '#1c3d28'
                }]
            },
            options: {
                ...commonOptions,
                indexAxis: 'y'
            }
        });

        window.monthlyChart = new Chart(monthlyCtx, {
            type: 'line',
            data: {
                labels: @json($monthLabels),
                datasets: [{
                    label: 'Monthly Revenue',
                    data: @json($monthValues),
                    borderColor: '#1c3d28',
                    backgroundColor: 'rgba(28,61,40,0.08)',
                    fill: true,
                    tension: 0.4
                }]
            },
            options: commonOptions
        });
    @endif
</script>
@endpush