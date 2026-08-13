@extends('layouts.app')

@push('styles')
    @vite('resources/css/profile.css')
@endpush

@section('content')
<div class="container py-5">
    <div class="row justify-content-center">
        <div class="col-md-8">

            @if(session('success'))
                <div class="alert-success mb-3">
                    <i class="bi bi-check-circle"></i> {{ session('success') }}
                </div>
            @endif

            @if(session('error'))
                <div class="alert-warning mb-3">
                    <i class="bi bi-exclamation-triangle"></i> {{ session('error') }}
                </div>
            @endif

            <div class="settings-intro">
                <div class="settings-avatar">{{ strtoupper(substr($user->name, 0, 1)) }}</div>
                    <h4 class="settings-name">{{ $user->name }}</h4>
            </div>

            <div class="settings-section">
                <div class="settings-section-head">
                    <h6>Account details</h6>
                    <button type="button" class="btn-edit" data-bs-toggle="modal" data-bs-target="#editProfileModal">
                        Edit
                    </button>
                </div>

                <div class="settings-list">
                    <div class="settings-row">
                        <span class="settings-label">Full name</span>
                        <span class="settings-value">{{ $user->name }}</span>
                    </div>
                    <div class="settings-row">
                        <span class="settings-label">Email address</span>
                        <span class="settings-value">{{ $user->email }}</span>
                    </div>
                    <div class="settings-row">
                        <span class="settings-label">Home address</span>
                        <span class="settings-value">{{ $user->home_address ?: 'Not provided' }}</span>
                    </div>
                    <div class="settings-row">
                        <span class="settings-label">Phone number</span>
                        <span class="settings-value">{{ $user->phone ?: 'Not provided' }}</span>
                    </div>
                </div>
            </div>

            {{-- Edit Profile Modal --}}
            <div class="modal fade" id="editProfileModal" tabindex="-1" aria-labelledby="editProfileModalLabel" aria-hidden="true">
                <div class="modal-dialog modal-dialog-centered">
                    <div class="modal-content">
                        <div class="modal-header custom-modal-header">
                            <h5 class="modal-title" id="editProfileModalLabel">
                                Update profile
                            </h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>

                        <form action="{{ route('profile.update') }}" method="POST">
                            @csrf
                            @method('PUT')

                            <div class="modal-body custom-modal-body">

                                <div class="form-group">
                                    <label for="modal-input-name" class="form-label-custom">
                                        Full name
                                    </label>
                                    <input type="text" class="form-control" id="modal-input-name"
                                           name="name" value="{{ old('name', $user->name) }}" required>
                                    @error('name') <div class="text-danger small mt-1">{{ $message }}</div> @enderror
                                </div>

                                <div class="form-group">
                                    <label for="modal-input-email" class="form-label-custom">
                                        Email address
                                    </label>
                                    <input type="email" class="form-control" id="modal-input-email"
                                           name="email" value="{{ old('email', $user->email) }}" required>
                                    @error('email') <div class="text-danger small mt-1">{{ $message }}</div> @enderror
                                </div>

                                <div class="form-group">
                                    <label for="modal-input-phone" class="form-label-custom">
                                        Phone number
                                    </label>
                                    <input type="text" class="form-control" id="modal-input-phone"
                                           name="phone" value="{{ old('phone', $user->phone) }}">
                                    @error('phone') <div class="text-danger small mt-1">{{ $message }}</div> @enderror
                                </div>

                                <div class="form-group">
                                    <label for="modal-input-address" class="form-label-custom">
                                        Home address
                                    </label>
                                    <textarea class="form-control" id="modal-input-address"
                                              name="home_address" rows="3">{{ old('home_address', $user->home_address) }}</textarea>
                                    @error('home_address') <div class="text-danger small mt-1">{{ $message }}</div> @enderror
                                </div>

                            </div>

                            <div class="modal-footer custom-modal-footer">
                                <button type="button" class="btn btn-light" data-bs-dismiss="modal">
                                    Cancel
                                </button>
                                <button type="submit" class="btn btn-success btn-save">
                                    Save changes
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>

        </div>
    </div>
</div>
@endsection

@push('scripts')
@if($errors->any())
<script>
    document.addEventListener('DOMContentLoaded', () => {
        const modal = new bootstrap.Modal(document.getElementById('editProfileModal'));
        modal.show();
    });
</script>
@endif
@endpush