<?php
/**
 * Plantilla de configuración del panel privado de visitas (/md-visitas/).
 * En Hostinger: copiá este archivo a "config.php" y pegá tu clave secreta TOTP
 * (la misma que cargás en Google Authenticator).
 * El archivo config.php real está en .gitignore para no exponerse en GitHub.
 */

declare(strict_types=1);

// Clave secreta Base32 para Google Authenticator (RFC 6238, 6 dígitos, 30 s)
const STATS_TOTP_SECRET = 'CAMBIAR_POR_TU_SECRETO_BASE32';

// Sal privada para generar hashes diarios anónimos y firmar cookies (cambiá por texto largo aleatorio)
const STATS_SALT = 'cambia_esta_sal_secreta_por_una_cadena_larga_aleatoria';

// Zona horaria para fechas y horarios del panel
const STATS_TIMEZONE = 'America/Argentina/Buenos_Aires';

// Archivos de datos JSON (bloqueados por md-visitas/.htaccess)
const STATS_VISITS_FILE = __DIR__ . '/visits.json';
const STATS_GEO_CACHE_FILE = __DIR__ . '/geo-cache.json';
