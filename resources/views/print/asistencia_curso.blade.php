<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reporte de Asistencia - {{ $cursoSeleccionado ? $cursoSeleccionado->nombreCompleto() : 'Todos los Cursos' }}</title>
    <style>
        * { box-sizing: border-box; }
        body {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
            color: #18181b;
            background: #f4f4f5;
            margin: 0;
            padding: 16px;
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }
        .sheet {
            max-width: 820px;
            margin: 0 auto;
            background: #ffffff;
            padding: 20px 24px;
            border-radius: 8px;
            box-shadow: 0 1px 4px rgba(0, 0, 0, 0.08);
        }
        .toolbar {
            max-width: 820px;
            margin: 0 auto 12px auto;
            display: flex;
            justify-content: flex-end;
            gap: 8px;
        }
        .btn {
            border: 1px solid #d4d4d8;
            background: #ffffff;
            color: #18181b;
            padding: 6px 12px;
            border-radius: 6px;
            font-size: 12px;
            font-weight: 600;
            cursor: pointer;
        }
        .btn-primary {
            background: #18181b;
            border-color: #18181b;
            color: #ffffff;
        }
        .header {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            border-bottom: 1.5px solid #18181b;
            padding-bottom: 8px;
            margin-bottom: 10px;
        }
        .school-name {
            font-size: 10px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            color: #52525b;
        }
        .report-title {
            font-size: 16px;
            font-weight: 800;
            margin: 2px 0;
        }
        .meta {
            font-size: 11px;
            color: #52525b;
        }
        .meta-right {
            text-align: right;
            font-size: 10px;
            color: #52525b;
            line-height: 1.4;
        }
        .summary {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 8px;
            margin-bottom: 10px;
        }
        .summary-card {
            border: 1px solid #e4e4e7;
            border-radius: 5px;
            padding: 5px 10px;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .summary-card.critical {
            border-color: #fecaca;
            background: #fef2f2;
            color: #b91c1c;
        }
        .summary-label {
            font-size: 9.5px;
            font-weight: 700;
            text-transform: uppercase;
        }
        .summary-value {
            font-size: 14px;
            font-weight: 800;
        }
        table {
            width: 100%;
            border-collapse: collapse;
            font-size: 10px;
            line-height: 1.25;
        }
        thead {
            display: table-header-group;
        }
        tr {
            page-break-inside: avoid;
        }
        th {
            background: #f4f4f5;
            border-bottom: 1.5px solid #d4d4d8;
            padding: 5px 4px;
            text-align: left;
            font-size: 9px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.02em;
            color: #3f3f46;
            white-space: nowrap;
        }
        td {
            border-bottom: 1px solid #e4e4e7;
            padding: 3.5px 4px;
            vertical-align: middle;
        }
        tr.row-critical {
            background: #fef2f2;
        }
        .text-center { text-align: center; }
        .nowrap { white-space: nowrap; }
        .mono { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; }
        .sub { font-size: 9px; color: #71717a; display: block; }
        .pct-real { font-size: 9px; color: #71717a; font-weight: 500; margin-left: 3px; }
        .badge {
            display: inline-block;
            padding: 1.5px 6px;
            border-radius: 9999px;
            font-weight: 700;
            font-size: 9.5px;
            white-space: nowrap;
        }
        .badge-ok { background: #d1fae5; color: #065f46; }
        .badge-critical { background: #fee2e2; color: #991b1b; }
        @media print {
            body { background: #ffffff; padding: 0; }
            .toolbar { display: none; }
            .sheet { box-shadow: none; padding: 0; max-width: 100%; }
            @page { size: A4 portrait; margin: 8mm 10mm; }
        }
    </style>
</head>
<body>
    <div class="toolbar">
        <button class="btn" onclick="window.close()">Cerrar</button>
        <button class="btn btn-primary" onclick="window.print()">Imprimir / Guardar PDF</button>
    </div>

    <div class="sheet">
        <div class="header">
            <div>
                <div class="school-name">{{ $school->name }}</div>
                <div class="report-title">Reporte de Asistencia · {{ $cursoSeleccionado ? $cursoSeleccionado->nombreCompleto() : 'Todos los Cursos' }}</div>
                <div class="meta">Periodo: <strong>{{ $periodoLabel }}</strong></div>
            </div>
            <div class="meta-right">
                <div>Emitido: {{ now('America/Santiago')->format('d/m/Y H:i') }}</div>
                @if ($ultimaActualizacion)
                    <div>Datos Fullcollege: {{ $ultimaActualizacion->timezone('America/Santiago')->format('d/m/Y H:i') }}</div>
                @endif
            </div>
        </div>

        <div class="summary">
            <div class="summary-card">
                <span class="summary-label">Estudiantes</span>
                <span class="summary-value">{{ $filas->count() }}</span>
            </div>
            <div class="summary-card critical">
                <span class="summary-label">Críticos (&lt; 85%)</span>
                <span class="summary-value">{{ $totalCriticos }}</span>
            </div>
            <div class="summary-card">
                <span class="summary-label">Promedio Asistencia</span>
                <span class="summary-value">{{ number_format($promedioAsistencia, 1) }}%</span>
            </div>
        </div>

        <table>
            <thead>
                <tr>
                    <th class="text-center" style="width: 26px;">N°</th>
                    <th>Estudiante</th>
                    <th style="width: 96px;">RUT</th>
                    <th class="text-center" style="width: 105px;">Inasist. Real</th>
                    <th class="text-center" style="width: 68px;">Justif.</th>
                    <th class="text-center" style="width: 72px;">Inasist. Final</th>
                    <th class="text-center" style="width: 66px;">Porcentaje</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($filas as $fila)
                    <tr class="{{ $fila['nivel_alerta'] === 'critica' ? 'row-critical' : '' }}">
                        <td class="text-center mono">{{ $fila['nro_lista'] ?? '—' }}</td>
                        <td>
                            <strong>{{ $fila['nombre'] }}</strong>
                            @if (! $cursoSeleccionado)
                                <span class="sub">{{ $fila['curso_nombre'] }}</span>
                            @endif
                        </td>
                        <td class="mono nowrap">{{ $fila['rut'] }}</td>
                        <td class="text-center nowrap">
                            <strong>{{ $fila['inasistencias_reales'] }}</strong>
                            <span class="pct-real">({{ number_format($fila['porcentaje_real'], 1) }}% real)</span>
                        </td>
                        <td class="text-center">{{ $fila['dias_justificados'] }}</td>
                        <td class="text-center"><strong>{{ $fila['inasistencia_final'] }}</strong></td>
                        <td class="text-center">
                            <span class="badge {{ $fila['nivel_alerta'] === 'critica' ? 'badge-critical' : 'badge-ok' }}">
                                {{ number_format($fila['porcentaje'], 1) }}%
                            </span>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" class="text-center" style="padding: 16px; color: #71717a;">
                            No hay registros de asistencia para los filtros seleccionados.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</body>
</html>
