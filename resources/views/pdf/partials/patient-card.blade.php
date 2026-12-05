{{-- Datos del paciente — parcial reutilizable. Espera: $patient, $doctor (opcional). --}}
<table class="patient-card">
    <tr>
        <td width="16%"><span class="label">Paciente</span></td>
        <td width="40%"><strong>{{ $patient->paternal_last_name }} {{ $patient->maternal_last_name }} {{ $patient->first_name }}</strong></td>
        <td width="16%"><span class="label">Edad / Sexo</span></td>
        <td width="28%">{{ $patient->age !== null ? $patient->age . ' años' : 'N/D' }} / {{ $patient->sex === 'M' ? 'Masculino' : 'Femenino' }}</td>
    </tr>
    <tr>
        <td><span class="label">Médico tratante</span></td>
        <td>{{ ($doctor ?? null)?->name ?? 'A QUIEN CORRESPONDA' }}</td>
        <td><span class="label">Fecha de nacimiento</span></td>
        <td>{{ $patient->birth_date ? \Carbon\Carbon::parse($patient->birth_date)->format('d/m/Y') : 'N/D' }}</td>
    </tr>
</table>
