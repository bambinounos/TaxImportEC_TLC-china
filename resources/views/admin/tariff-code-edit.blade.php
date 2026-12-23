@extends('layouts.app')

@section('content')
<div class="container-fluid">
    <div class="row">
        <div class="col-md-12">
            <div class="card">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h4><i class="fas fa-edit"></i> Editar Código Arancelario: {{ $tariffCode->hs_code }}</h4>
                    <div>
                        <a href="{{ route('admin.tariff-codes.show', $tariffCode) }}" class="btn btn-info me-2">
                            <i class="fas fa-eye"></i> Ver Detalle
                        </a>
                        <a href="{{ route('admin.tariff-codes') }}" class="btn btn-secondary">
                            <i class="fas fa-arrow-left"></i> Volver al Catálogo
                        </a>
                    </div>
                </div>
                <div class="card-body">
                    @if ($errors->any())
                        <div class="alert alert-danger">
                            <ul class="mb-0">
                                @foreach ($errors->all() as $error)
                                    <li>{{ $error }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    <form action="{{ route('admin.tariff-codes.update', $tariffCode) }}" method="POST">
                        @csrf
                        @method('PUT')
                        <input type="hidden" name="hierarchy_level" value="{{ $tariffCode->hierarchy_level }}">
                        <input type="hidden" name="parent_code" value="{{ $tariffCode->parent_code }}">
                        <input type="hidden" name="order_number" value="{{ $tariffCode->order_number }}">
                        
                        <div class="row">
                            <div class="col-md-6">
                                <div class="form-group mb-3">
                                    <label for="hs_code" class="form-label">Código HS <span class="text-danger">*</span></label>
                                    <input type="text" class="form-control @error('hs_code') is-invalid @enderror" 
                                           id="hs_code" name="hs_code" value="{{ old('hs_code', $tariffCode->hs_code) }}" 
                                           placeholder="Ej: 1234567890" maxlength="20" required>
                                    @error('hs_code')
                                        <div class="invalid-feedback">{{ $message }}</div>
                                    @enderror
                                </div>
                            </div>
                            
                            <div class="col-md-3">
                                <div class="form-group mb-3">
                                    <label for="base_tariff_rate" class="form-label">Arancel Base (%) <span class="text-danger">*</span></label>
                                    <input type="number" class="form-control @error('base_tariff_rate') is-invalid @enderror" 
                                           id="base_tariff_rate" name="base_tariff_rate" value="{{ old('base_tariff_rate', $tariffCode->base_tariff_rate) }}" 
                                           step="0.01" min="0" max="100" required>
                                    @error('base_tariff_rate')
                                        <div class="invalid-feedback">{{ $message }}</div>
                                    @enderror
                                </div>
                            </div>
                            
                            <div class="col-md-3">
                                <div class="form-group mb-3">
                                    <label for="iva_rate" class="form-label">IVA (%) <span class="text-danger">*</span></label>
                                    <input type="number" class="form-control @error('iva_rate') is-invalid @enderror" 
                                           id="iva_rate" name="iva_rate" value="{{ old('iva_rate', $tariffCode->iva_rate) }}" 
                                           step="0.01" min="0" max="100" required>
                                    @error('iva_rate')
                                        <div class="invalid-feedback">{{ $message }}</div>
                                    @enderror
                                </div>
                            </div>
                        </div>

                        <div class="row">
                            <div class="col-md-4">
                                <div class="form-group mb-3">
                                    <label for="unit" class="form-label">Unidad Física</label>
                                    <input type="text" class="form-control @error('unit') is-invalid @enderror" 
                                           id="unit" name="unit" value="{{ old('unit', $tariffCode->unit) }}" 
                                           placeholder="Ej: NUMERO DE UNIDADES, KILOGRAMO BRUTO" maxlength="40">
                                    @error('unit')
                                        <div class="invalid-feedback">{{ $message }}</div>
                                    @enderror
                                </div>
                            </div>
                            <div class="col-md-4">
                                <div class="form-group mb-3">
                                    <label for="specific_tariff_rate" class="form-label">Arancel Específico (USD)</label>
                                    <input type="number" step="0.01" min="0" class="form-control @error('specific_tariff_rate') is-invalid @enderror"
                                           id="specific_tariff_rate" name="specific_tariff_rate" value="{{ old('specific_tariff_rate', $tariffCode->specific_tariff_rate) }}">
                                </div>
                            </div>
                            <div class="col-md-4">
                                <div class="form-group mb-3">
                                    <label for="specific_tariff_unit" class="form-label">Base Arancel Específico</label>
                                    <input type="text" class="form-control @error('specific_tariff_unit') is-invalid @enderror"
                                           id="specific_tariff_unit" name="specific_tariff_unit" value="{{ old('specific_tariff_unit', $tariffCode->specific_tariff_unit) }}"
                                           placeholder="Ej: PESO NETO, NUMERO DE UNIDADES" maxlength="40">
                                </div>
                            </div>
                        </div>

                        <div class="row">
                            <div class="col-md-6">
                                <div class="form-group mb-3">
                                    <label for="ice_rate" class="form-label">Tasa ICE Oficial SENAE (%)</label>
                                    <input type="number" step="0.01" min="0" class="form-control @error('ice_rate') is-invalid @enderror"
                                           id="ice_rate" name="ice_rate" value="{{ old('ice_rate', $tariffCode->ice_rate) }}" placeholder="Opcional si aplica ICE">
                                </div>
                            </div>
                            
                            <div class="col-md-6">
                                <div class="form-group mb-3">
                                    <label class="form-label">Configuración</label>
                                    <div class="d-flex gap-3">
                                        <div class="form-check">
                                            <input class="form-check-input" type="checkbox" id="has_ice" name="has_ice" value="1" 
                                                   {{ old('has_ice', $tariffCode->has_ice) ? 'checked' : '' }}>
                                            <label class="form-check-label" for="has_ice">
                                                Tiene ICE
                                            </label>
                                        </div>
                                        <div class="form-check">
                                            <input class="form-check-input" type="checkbox" id="is_active" name="is_active" value="1" 
                                                   {{ old('is_active', $tariffCode->is_active) ? 'checked' : '' }}>
                                            <label class="form-check-label" for="is_active">
                                                Código Activo
                                            </label>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="form-group mb-3">
                            <label for="description_en" class="form-label">Descripción en Inglés <span class="text-danger">*</span></label>
                            <textarea class="form-control @error('description_en') is-invalid @enderror" 
                                      id="description_en" name="description_en" rows="3" 
                                      maxlength="500" required>{{ old('description_en', $tariffCode->description_en) }}</textarea>
                            @error('description_en')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>

                        <div class="form-group mb-3">
                            <label for="description_es" class="form-label">Descripción en Español <span class="text-danger">*</span></label>
                            <textarea class="form-control @error('description_es') is-invalid @enderror" 
                                      id="description_es" name="description_es" rows="3" 
                                      maxlength="500" required>{{ old('description_es', $tariffCode->description_es) }}</textarea>
                            @error('description_es')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>


                        <div class="d-flex justify-content-between">
                            <div>
                                <small class="text-muted">
                                    <i class="fas fa-info-circle"></i> 
                                    Creado: {{ $tariffCode->created_at->format('d/m/Y H:i') }} | 
                                    Actualizado: {{ $tariffCode->updated_at->format('d/m/Y H:i') }}
                                </small>
                            </div>
                            <div>
                                <a href="{{ route('admin.tariff-codes') }}" class="btn btn-secondary me-2">Cancelar</a>
                                <button type="submit" class="btn btn-primary">
                                    <i class="fas fa-save"></i> Actualizar Código Arancelario
                                </button>
                            </div>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection
