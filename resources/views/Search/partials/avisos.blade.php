{{-- Avisos de la biblioteca virtual: mensajes del sistema y errores de validación --}}
@if(session('error'))
    <div class="mb-4 p-4 border border-red-200 rounded-lg bg-red-50 text-red-700" role="alert">
        {{ session('error') }}
    </div>
@endif

@if(session('warning'))
    <div class="mb-4 p-4 border border-yellow-200 rounded-lg bg-yellow-50 text-yellow-800" role="alert">
        {{ session('warning') }}
    </div>
@endif

@if(isset($errors) && $errors->any())
    <div class="mb-4 p-4 border border-red-200 rounded-lg bg-red-50 text-red-700" role="alert">
        @foreach($errors->all() as $error)
            <p>{{ $error }}</p>
        @endforeach
    </div>
@endif
