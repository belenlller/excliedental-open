{{-- Datos del paciente — parcial reutilizable. Espera: $patient, $doctor (opcional). --}}
<table class="patient-card">
    <tr>
        <td width="16%"><span class="label">Paciente</span></td>
        <td width="40%"><strong>{{ $patient->paternal_last_name }} {{ $patient->maternal_last_name }} {{ $patient->first_name }}</strong></td>
        @php
            $g = $patient->gender;
            $genderLabel = match (strtoupper((string) $g)) {
                'F', 'FEMENINO' => 'Femenino',
                'M', 'MASCULINO' => 'Masculino',
                '' => 'N/D',
                default => ucfirst((string) $g),
            };
        @endphp
        <td width="16%"><span class="label">Edad / Sexo</span></td>
        <td width="28%">{{ $patient->age !== null ? $patient->age . ' años' : 'N/D' }} / {{ $genderLabel }}</td>
    </tr>
    <tr>
        <td><span class="label">Médico tratante</span></td>
        <td>{{ ($doctor ?? null)?->name ?? 'A QUIEN CORRESPONDA' }}</td>
        <td><span class="label">Fecha de nacimiento</span></td>
        <td>{{ $patient->birth_date ? \Carbon\Carbon::parse($patient->birth_date)->format('d/m/Y') : 'N/D' }}</td>
    </tr>
    <tr>
        <td><span class="label">CURP</span></td>
        <td class="tabular-nums">{{ $patient->curp ?: 'N/D' }}</td>
        <td><span class="label">Expediente</span></td>
        <td class="tabular-nums">EXP-{{ str_pad((string) $patient->id, 6, '0', STR_PAD_LEFT) }}</td>
    </tr>
</table>
