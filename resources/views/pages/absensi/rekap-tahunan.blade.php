@extends('layouts/layoutMaster')

@section('title', 'Rekap Tahunan')

@section('content')
   <div class="container-xxl flex-grow-1 container-p-y">
      <div class="d-flex justify-content-between align-items-center mb-4">
         <h4 class="fw-bold mb-0">
            <span class="text-muted fw-light">Absensi /</span> Rekap Tahunan
         </h4>
         <a href="{{ route('absensi.rekap') }}" class="btn btn-outline-secondary">
            <i class="ri-arrow-left-line me-1"></i>Rekap Bulanan
         </a>
      </div>

      <div class="card mb-4">
         <div class="card-body">
            <form method="GET" action="{{ route('absensi.rekap-tahunan') }}" class="row g-3">
               <div class="col-md-4">
                  <label class="form-label" for="tahun">Tahun</label>
                  <select name="tahun" id="tahun" class="form-select">
                     @for ($y = now()->year; $y >= now()->year - 5; $y--)
                        <option value="{{ $y }}" {{ $tahun == $y ? 'selected' : '' }}>{{ $y }}</option>
                     @endfor
                  </select>
               </div>
               <div class="col-md-8 d-flex align-items-end gap-2">
                  <button type="submit" class="btn btn-primary">
                     <i class="ri-filter-line me-1"></i>Filter
                  </button>
                  <button type="submit" class="btn btn-success" formaction="{{ route('absensi.rekap-tahunan.export') }}">
                     <i class="ri-file-excel-line me-1"></i>Export Excel
                  </button>
                  @include('pages.absensi.partials.rekap-kecuali')
               </div>
            </form>
         </div>
      </div>

      <div class="card">
         <div class="card-body table-responsive">
            @include('pages.absensi.partials.rekap-tahunan-tabel')
         </div>
      </div>
   </div>
@endsection
