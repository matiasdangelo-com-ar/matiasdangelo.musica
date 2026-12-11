<?php
/**
 * Plantilla de configuración del panel privado de visitas (/md-visitas/).
 * En Hostinger: renombrá o copiá este archivo a "config.php" y definí tu contraseña.
 * El archivo config.php real está en .gitignore para no exponerse en GitHub.
 */

declare(strict_types=1);

// Contraseña para ingresar a https://matiasdangelo.com.ar/md-visitas/
const STATS_PASSWORD = 'CAMBIAR_POR_TU_CLAVE_SEGURA';

// Opcional: si preferís usar hash bcrypt (password_hash), pegalo acá y dejá STATS_PASSWORD vacío
const STATS_PASSWORD_HASH = '';

// Sal privada para generar hashes diarios anónimos (cambiá estos caracteres por cualquier texto largo)
const STATS_SALT = 'cambia_esta_sal_secreta_por_una_cadena_larga_aleatoria';

// Zona horaria para fechas y horarios del panel
const STATS_TIMEZONE = 'America/Argentina/Buenos_Aires';

// Archivos de datos JSON (bloqueados por md-visitas/.htaccess)
const STATS_VISITS_FILE = __DIR__ . '/visits.json';
const STATS_GEO_CACHE_FILE = __DIR__ . '/geo-cache.json';
