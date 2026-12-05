<?php

namespace App\Enums;

enum UserRole: int
{
    case ADMIN = 1;
    case ADMINISTRATIVO = 2;
    case MEDICO = 3;
    case DOCTOR = 4;
    case TECNICO = 5;
    case DOCTOR_EXTERNO = 6;
    case CAPTURISTA = 7;
    // Rol operativo principal de la clínica (el más numeroso). Un importador de usuarios
    // de otro sistema debe TRADUCIR sus IDs de rol a estos, nunca copiarlos crudos.
    case RECEPCION = 8;
    case DEPENDENCIA = 9;
    // Hospital Escuela: roles docentes de radiología (legado; en proceso de retiro).
    case RADIOLOGO_MAESTRO = 10;
    case RADIOLOGO_RESIDENTE = 11;
    // Roles quirúrgicos propios del HIS (cirugía ambulatoria).
    case CIRUJANO = 12;
    case ANESTESIOLOGO = 13;
    case ENFERMERIA = 14;

    public function label(): string
    {
        return match($this) {
            self::ADMIN => 'Administrador',
            self::ADMINISTRATIVO => 'Administrativo',
            self::MEDICO => 'Médico',
            self::DOCTOR => 'Doctor',
            self::TECNICO => 'Técnico',
            self::DOCTOR_EXTERNO => 'Médico Externo',
            self::CAPTURISTA => 'Capturista',
            self::RECEPCION => 'Recepción',
            self::DEPENDENCIA => 'Dependencia',
            self::RADIOLOGO_MAESTRO => 'Radiólogo Maestro',
            self::RADIOLOGO_RESIDENTE => 'Radiólogo Residente',
            self::CIRUJANO => 'Cirujano',
            self::ANESTESIOLOGO => 'Anestesiólogo',
            self::ENFERMERIA => 'Enfermería',
        };
    }

    /** Roles del programa docente (Residentes Aplicados / Hospital Escuela). */
    public static function docentes(): array
    {
        return [self::RADIOLOGO_MAESTRO, self::RADIOLOGO_RESIDENTE];
    }

    /** Roles clínicos del quirófano (cirugía ambulatoria). */
    public static function quirurgicos(): array
    {
        return [self::CIRUJANO, self::ANESTESIOLOGO, self::ENFERMERIA];
    }
}
