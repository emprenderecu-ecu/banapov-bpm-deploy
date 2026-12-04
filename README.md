# Sistema BPM Banapov · despliegue

Versión de producción lista para que cPanel la despliegue con **Git™ Version Control**.
No es el código fuente: ese vive en el repositorio `banapov-bpm`. No edites aquí; este repositorio
se reemplaza con `herramientas/publicar_despliegue.command` del código fuente.

- `publico/`: los archivos del subdominio (PHP, `.htaccess`, `app.html`, `VERSION.txt`).
- `.cpanel.yml`: copia `publico/` a la ruta escrita en `~/.banapov_destino` del hosting.
  Si falta o no existe, no copia nada. Nunca toca `config.php`.

Actualizar en cPanel: Git™ Version Control > Administrar > Extraer o desplegar >
**Update from Remote** y luego **Deploy HEAD Commit**.

La guía completa está en `hosting/LEEME_HOSTING.md` del código fuente.
