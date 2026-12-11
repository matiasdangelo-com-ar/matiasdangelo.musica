# Matias Dangelo — Sitio Web Oficial

Sitio web estático, liviano y 100 % propio (HTML5 + CSS3 + JavaScript Vanilla + JSON + panel privado de estadísticas en PHP/JSON), listo para subir directamente a **Hostinger** sin WordPress, sin plugins y sin base de datos.

## Estructura del proyecto

- `index.html` — Página principal (HTML semántico, SEO y OpenGraph).
- `404.html` — Página de error 404 personalizada.
- `assets/css/styles.css` — Estilos propios (paleta negro obsidiana, verde esmeralda/petróleo y azul profundo).
- `assets/fonts/Pointless.ttf` — Fuente artística autoalojada para **MATIAS DANGELO**.
- `assets/js/main.js` — Navegación móvil, transición del top bar, reproductores YouTube (playlist y videoclip), visor Lightbox de galería, flecha flotante de avance y registro silencioso de visitas.
- `assets/img/` — Fotografías optimizadas en formato WebP + imagen OpenGraph (`og-matias-dangelo.jpg`) + monograma `logo-md.svg` y `favicon.svg`.
- `data/content.json` — Archivo editable en JSON con biografía, ficha del álbum, enlaces y galería.
- `api/v.php` — Punto de entrada silencioso para registrar visitas sin exponer la ruta del panel.
- `md-visitas/` — Panel privado de estadísticas por **localidad, provincia y país** (accesible solo con contraseña en `/md-visitas/`, desindexado con `noindex, nofollow`, sin cookies para visitantes y sin base de datos).
- `.htaccess` — Redirección a HTTPS, compresión GZIP, caché de imágenes/fuentes y cabeceras de seguridad.

## Cómo publicar en Hostinger

1. **Cambiar la contraseña del panel privado:** abrí `md-visitas/config.php` y cambiá `STATS_PASSWORD` por tu propia contraseña segura.
2. **Limpiar el servidor:** en el Administrador de Archivos de Hostinger, vaciá la carpeta `public_html/` (si todavía quedan archivos de WordPress).
3. **Subir los archivos de la web:** subí `index.html`, `404.html`, `.htaccess`, `robots.txt`, `sitemap.xml`, `assets/`, `data/`, `api/` y `md-visitas/` dentro de `public_html/`. *(No hace falta subir tus carpetas fuente `LOGOS/` ni `FOTOS/`.)*
4. **Consultar tus estadísticas:** ingresá a `https://matiasdangelo.com.ar/md-visitas/` con tu contraseña.

## Vista previa en tu PC

- Si abrís `index.html` con doble clic (`file://`), YouTube bloquea los reproductores incrustados por política de origen (Error 153), por lo que la web ofrece enlaces directos a YouTube automáticamente.
- Para ver los reproductores incrustados igual que en Hostinger, abrí una terminal en esta carpeta y ejecutá:
  ```bash
  python -m http.server 8765
  ```
  Luego ingresá a `http://localhost:8765`.
  *(El panel `/md-visitas/` usa PHP, por lo que funcionará automáticamente al subirlo a Hostinger.)*
