@php $edit = $edit ?? false; @endphp
@php $prefix = $edit ? 'edit_' : ''; @endphp

<label class="form-label">Product Name</label>
<input type="text" class="form-input" name="name" id="{{ $prefix }}name" required>

@if($edit)
    <label class="form-label">Product Code</label>
    <input type="text" class="form-input" id="{{ $prefix }}code" disabled>
@endif

<label class="form-label">Category</label>
<select class="form-input" name="category" id="{{ $prefix }}category" @disabled($edit) required>
    <option value="Cups">Cups</option>
    <option value="Containers">Containers</option>
    <option value="Utensils">Utensils</option>
    <option value="Carry Bags">Carry Bags</option>
    <option value="Trays">Trays</option>
</select>

<label class="form-label">Description</label>
<textarea class="form-input" name="description" id="{{ $prefix }}description" rows="3"></textarea>

<label class="form-label">Price (RM)</label>
<input type="number" class="form-input" name="price" id="{{ $prefix }}price" step="0.01" min="0.01" required>

<label class="form-label">Pieces per Carton</label>
<input type="number" class="form-input" name="pcs_per_ctn" id="{{ $prefix }}pcs_per_ctn" min="1" required>

<label class="form-label">Stock (Cartons)</label>
<input type="number" class="form-input" name="stock_quantity" id="{{ $prefix }}stock_quantity" min="0" required>

<label class="form-label">Product Image</label>
<input type="file" class="form-input" name="image" accept="image/*" {{ $edit ? '' : 'required' }}>
