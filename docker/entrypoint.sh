#!/bin/sh
set -e

# --- Staging/demo opcional: SQLite con datos demo (sin PHI) ---
# Si SEED_DEMO=true, prepara el archivo SQLite y siembra el DatabaseSeeder (demo).
if [ "$SEED_DEMO" = "true" ]; then
    DB_FILE="${DB_DATABASE:-/var/www/html/database/database.sqlite}"
    mkdir -p "$(dirname "$DB_FILE")"
    touch "$DB_FILE"
    chown -R www-data:www-data "$(dirname "$DB_FILE")"
fi

# Cachear configuración y vistas (las rutas no se cachean).
php artisan config:cache
php artisan view:cache

if [ "$SEED_DEMO" = "true" ]; then
    echo "Sembrando datos demo en SQLite (sin PHI)..."
    php artisan migrate:fresh --seed --force
elif [ "$RUN_MIGRATIONS" = "true" ]; then
    echo "Ejecutando migraciones de base de datos..."
    php artisan migrate --force
fi

# Catálogos idempotentes (equipos de la agenda). Seguro de re-correr: firstOrCreate.
# Aquí NO van cuentas ni pacientes de demostración: eso pide su propia variable (abajo).
if [ "$SEED_CATALOGS" = "true" ]; then
    echo "Sembrando catálogos idempotentes..."
    php artisan db:seed --class=EquipmentSeeder --force
    php artisan db:seed --class=SurgicalCatalogSeeder --force
    php artisan db:seed --class=WarehouseSeeder --force
    # Existía y no lo alcanzaba ninguna rama del arranque (02-sep-2026).
    # Idempotente: seguro de re-correr en cada arranque del contenedor.
    php artisan db:seed --class=DiscountReasonSeeder --force || true
    php artisan db:seed --class=DentalCatalogSeeder --force || true
    php artisan db:seed --class=WardSeeder --force
    php artisan db:seed --class=AiModelsSeeder --force
    php artisan db:seed --class=BillingCatalogSeeder --force
    # Hospital Escuela: catálogo de logros/anti-logros (idempotente por key).
    php artisan db:seed --class=AchievementsSeeder --force
    # CIE-10/11 desde database/data/ si la instalación los descargó (ver README): en SEGUNDO PLANO
    # para no bloquear el arranque. Idempotente; sin los archivos solo avisa.
    (php artisan db:seed --class=MedicalCatalogsSeeder --force) &
fi

# Cuentas de demostración (contraseña conocida, ver DemoUsersSeeder), el paciente DEMO del Residente IA y el
# monedero de IA lleno para demostraciones. Solo con su variable propia y explícita: nunca en una instalación
# con datos reales, donde el saldo de IA lo recarga el administrador.
if [ "$SEED_DEMO_USERS" = "true" ]; then
    echo "Sembrando cuentas, paciente y monedero de IA de demostración (SEED_DEMO_USERS=true)..."
    php artisan db:seed --class=DemoUsersSeeder --force
    php artisan db:seed --class=AiWalletDemoSeeder --force
    # Paciente DEMO (embarazo ectópico, 8 estudios) para probar el Residente IA. Idempotente por flag.
    php artisan db:seed --class=DemoEctopicPatientSeeder --force || echo "DemoEctopicPatientSeeder falló (continúo)"
fi

# Reindexar el buscador (Meilisearch). Idempotente: scout:import re-sube los docs.
# Se activa puntualmente al provisionar/reindexar; puede quitarse después.
if [ "$SCOUT_IMPORT" = "true" ]; then
    echo "Reindexando pacientes y estudios en el buscador..."
    php artisan scout:import "App\\Models\\Patient" || echo "scout:import Patient falló (continúo)"
    php artisan scout:import "App\\Models\\StudyType" || echo "scout:import StudyType falló (continúo)"
fi

# Datos demo aditivos (sin PHI) para llenar la unidad demo. En SEGUNDO PLANO para NO bloquear
# el arranque de Apache (el seeder es pesado). Idempotente: se salta si ya sembró (marca por nota).
if [ "$SEED_DEMO_FILL" = "true" ]; then
    echo "Sembrando datos demo aditivos en segundo plano (sin PHI)..."
    (php artisan db:seed --class=DemoFillSeeder --force || echo "DemoFillSeeder falló (continúo)") &
fi

exec "$@"
