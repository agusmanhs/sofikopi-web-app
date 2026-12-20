<div class="dropdown">
   <button type="button" class="btn btn-outline-secondary dropdown-toggle" data-bs-toggle="dropdown"
      data-bs-auto-close="outside">
      <i class="ri-user-unfollow-line me-1"></i>Kecualikan Pegawai{{ count($kecuali) ? ' ('.count($kecuali).')' : '' }}
   </button>
   <div class="dropdown-menu p-3" style="max-height: 300px; overflow-y: auto; min-width: 280px;">
      <small class="text-muted d-block mb-2">Yang dicentang tidak masuk laporan. Klik Filter untuk menerapkan.</small>
      @foreach ($daftarPegawai as $id => $nama)
         <div class="form-check">
            <input class="form-check-input" type="checkbox" name="kecuali[]" value="{{ $id }}"
               id="kecuali-{{ $id }}" {{ in_array($id, $kecuali) ? 'checked' : '' }}>
            <label class="form-check-label" for="kecuali-{{ $id }}">{{ $nama }}</label>
         </div>
      @endforeach
   </div>
</div>
