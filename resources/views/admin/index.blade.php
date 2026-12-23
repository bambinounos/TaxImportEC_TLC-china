@extends('layouts.app')

@section('content')
<div class="container">
    <div class="row">
        <div class="col-md-12">
            <h1><i class="fas fa-cog"></i> Panel de Administración</h1>
            <p class="text-muted">Gestión de partidas arancelarias y configuraciones del sistema</p>
        </div>
    </div>

    @include('partials.alerts')

    <div class="row">
        <div class="col-md-3">
            <div class="card bg-primary text-white">
                <div class="card-body">
                    <div class="d-flex justify-content-between">
                        <div>
                            <h4>{{ number_format($stats['total_tariff_codes']) }}</h4>
                            <p class="mb-0">Partidas Arancelarias</p>
                        </div>
                        <div class="align-self-center">
                            <i class="fas fa-list-alt fa-2x"></i>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card bg-success text-white">
                <div class="card-body">
                    <div class="d-flex justify-content-between">
                        <div>
                            <h4>{{ number_format($stats['active_tariff_codes']) }}</h4>
                            <p class="mb-0">Partidas Activas</p>
                        </div>
                        <div class="align-self-center">
                            <i class="fas fa-check-circle fa-2x"></i>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card bg-info text-white">
                <div class="card-body">
                    <div class="d-flex justify-content-between">
                        <div>
                            <h4>{{ number_format($stats['total_tlc_schedules']) }}</h4>
                            <p class="mb-0">Cronogramas TLC</p>
                        </div>
                        <div class="align-self-center">
                            <i class="fas fa-calendar-alt fa-2x"></i>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card bg-warning text-white">
                <div class="card-body">
                    <div class="d-flex justify-content-between">
                        <div>
                            <h4>{{ number_format($stats['active_tlc_schedules']) }}</h4>
                            <p class="mb-0">TLC Activos</p>
                        </div>
                        <div class="align-self-center">
                            <i class="fas fa-handshake fa-2x"></i>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="row mt-4">
        <div class="col-md-6">
            <div class="card">
                <div class="card-header">
                    <h5 class="mb-0"><i class="fas fa-list-alt"></i> Gestión de Partidas Arancelarias</h5>
                </div>
                <div class="card-body">
                    <p class="card-text">Administrar las {{ number_format($stats['total_tariff_codes']) }} partidas arancelarias del sistema, incluyendo códigos HS, descripciones, tarifas base y configuraciones ICE.</p>
                    <a href="{{ route('admin.tariff-codes') }}" class="btn btn-primary">
                        <i class="fas fa-edit"></i> Administrar Partidas
                    </a>
                </div>
            </div>
        </div>
        <div class="col-md-6">
            <div class="card">
                <div class="card-header">
                    <h5 class="mb-0"><i class="fas fa-calendar-alt"></i> Cronogramas TLC China</h5>
                </div>
                <div class="card-body">
                    <p class="card-text">Gestionar los {{ number_format($stats['total_tlc_schedules']) }} cronogramas de reducción arancelaria del Tratado de Libre Comercio con China.</p>
                    <a href="{{ route('admin.tlc-schedules') }}" class="btn btn-info">
                        <i class="fas fa-handshake"></i> Ver Cronogramas TLC
                    </a>
                </div>
            </div>
        </div>
    </div>

    <div class="row mt-4">
        <div class="col-md-12">
            <div class="card">
                <div class="card-header">
                    <h5 class="mb-0"><i class="fas fa-info-circle"></i> Información del Sistema</h5>
                </div>
                <div class="card-body">
                    <div class="row">
                        <div class="col-md-6">
                            <h6>Base de Datos</h6>
                            <ul class="list-unstyled">
                                <li><strong>Partidas Arancelarias:</strong> {{ number_format($stats['total_tariff_codes']) }} códigos HS completos</li>
                                <li><strong>Cronogramas TLC:</strong> {{ number_format($stats['total_tlc_schedules']) }} entradas de reducción</li>
                                <li><strong>Cobertura:</strong> Todos los códigos arancelarios de Ecuador</li>
                            </ul>
                        </div>
                        <div class="col-md-6">
                            <h6>Funcionalidades</h6>
                            <ul class="list-unstyled">
                                <li><i class="fas fa-check text-success"></i> Cálculo automático de impuestos</li>
                                <li><i class="fas fa-check text-success"></i> Aplicación de TLC China</li>
                                <li><i class="fas fa-check text-success"></i> Exoneración ICE por producto</li>
                                <li><i class="fas fa-check text-success"></i> Códigos Liberatorios SENAE (IVA 0% / Arancel)</li>
                                <li><i class="fas fa-check text-success"></i> Importación/Exportación CSV</li>
                            </ul>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="row mt-4">
        <div class="col-md-12">
            <div class="card">
                <div class="card-header">
                    <h5 class="mb-0"><i class="fas fa-cogs"></i> Herramientas Administrativas</h5>
                </div>
                <div class="card-body">
                    <div class="row">
                        <div class="col-md-4 mb-3">
                            <a href="{{ route('admin.liberations.index') }}" class="btn btn-outline-primary btn-lg w-100">
                                <i class="fas fa-file-contract"></i><br>
                                Códigos Liberatorios SENAE
                            </a>
                        </div>
                        <div class="col-md-4 mb-3">
                            <a href="{{ route('admin.local-expenses-config') }}" class="btn btn-outline-success btn-lg w-100">
                                <i class="fas fa-cogs"></i><br>
                                Configuración Gastos Locales
                            </a>
                        </div>
                        <div class="col-md-4 mb-3">
                            <a href="{{ route('admin.tariff-codes') }}" class="btn btn-outline-dark btn-lg w-100">
                                <i class="fas fa-edit"></i><br>
                                Administrar Partidas
                            </a>
                        </div>
                        <div class="col-md-6 mb-3">
                            <a href="{{ route('admin.tlc-schedules') }}" class="btn btn-outline-info btn-lg w-100">
                                <i class="fas fa-handshake"></i><br>
                                Ver Cronogramas TLC
                            </a>
                        </div>
                        <div class="col-md-6 mb-3">
                            <form action="{{ route('admin.clear-cache') }}" method="POST">
                                @csrf
                                <button type="submit" class="btn btn-outline-danger btn-lg w-100">
                                    <i class="fas fa-trash-alt"></i><br>
                                    Borrar Caché
                                </button>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="row mt-4">
        <div class="col-md-12">
            <div class="card">
                <div class="card-header">
                    <h5 class="mb-0"><i class="fas fa-image"></i> Actualizar Favicon</h5>
                </div>
                <div class="card-body">
                    <form action="{{ route('admin.favicon.update') }}" method="POST" enctype="multipart/form-data">
                        @csrf
                        <div class="mb-3">
                            <label for="favicon" class="form-label">Seleccionar Favicon (.ico, .png, .jpg)</label>
                            <input class="form-control" type="file" id="favicon" name="favicon" accept=".ico,.png,.jpg,.jpeg" required>
                        </div>
                        <button type="submit" class="btn btn-primary">
                            <i class="fas fa-upload"></i> Subir Favicon
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection
