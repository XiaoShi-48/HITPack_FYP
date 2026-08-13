<div id="productModal" class="modal-overlay">
    <div class="modal-container">

        <div class="modal-header">
            <div>
                <h3 id="modalTitle">Add Product</h3>
                <p>Fill in the product details below</p>
            </div>
            <button onclick="closeModal()" class="modal-close">&times;</button>
        </div>

        {{-- CREATE --}}
        <form id="createForm"
              action="{{ route('admin.products.store') }}"
              method="POST" enctype="multipart/form-data">
            @csrf
            <div class="modal-body">
                @include('admin.products._form')
            </div>
            <div class="modal-footer">
                <button type="button" onclick="closeModal()" class="btn-cancel">Cancel</button>
                <button class="btn-primary">Save Product</button>
            </div>
        </form>

        {{-- EDIT --}}
        <form id="editForm" method="POST"
              enctype="multipart/form-data"
              style="display:none">
            @csrf
            @method('PUT')
            <div class="modal-body">
                @include('admin.products._form', ['edit' => true])
            </div>
            <div class="modal-footer">
                <button type="button" onclick="closeModal()" class="btn-cancel">Cancel</button>
                <button class="btn-primary">Update Product</button>
            </div>
        </form>

    </div>
</div>