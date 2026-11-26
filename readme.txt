=== Migrar URLs ===
Contributors: transforma
Requires at least: 6.0
Requires PHP: 7.4
Stable tag: 1.1.0
License: GPLv2 or later

Cambia un dominio antiguo por el nuevo en todo el sitio, conservando el resto de cada URL.

== Qué hace ==

* Menú lateral "🔁 Migrar URLs" (solo administradores).
* Buscar / Cambiar por: acepta la URL completa o solo el dominio. Se pueden agregar varias filas (por ejemplo WordPress y Moodle).
* Detecta el dominio en todas sus formas: https://, http://, sin protocolo, con barras escapadas (\/) y codificadas (%2F). Nunca lo confunde con un dominio más largo (dev-moodle-transforma no coincide con dev-transforma).
* Rastrea por lotes con barra de progreso:
  - Páginas y entradas, diseños de Elementor, menús, ajustes del sitio y de plugins, categorías y comentarios.
  - Código del tema activo (functions.php y demás archivos), de los plugins y de los mu-plugins.
  - wp-config.php solo se informa; nunca se edita.
* No toca usuarios, contraseñas, revisiones antiguas ni datos temporales (transients).
* "Cambiar de forma segura":
  - Base de datos: cambia el valor real. Los datos serializados se reconstruyen con sus longitudes correctas; si un dato ya venía dañado, se deja como está y se avisa.
  - Archivos de código: si el servidor permite escribirlos, se editan (escritura atómica y verificación de que el PHP sigue siendo válido). Si no hay permiso de escritura, no se tocan y quedan cubiertos por la corrección al vuelo.
  - Al terminar limpia la caché de Elementor y de WordPress.
* Corrección al vuelo: cambia el dominio en las páginas, respuestas AJAX/REST, redirecciones (wp_redirect y wp_safe_redirect), correos y peticiones del servidor. No afecta el escritorio de WordPress. Se puede desactivar o quitar por dominio.
* "💾 Descargar respaldo (sin cambiar nada)": después de rastrear, guarda y descarga en .json todo lo encontrado, sin modificar el sitio. Queda también en el historial para restaurarlo.
* Respaldo automático de cada dato y archivo cambiado: descargable en .json, "Deshacer" desde el historial y "Restaurar desde archivo". Lo que se haya editado después del cambio se respeta y no se sobrescribe.
* Historial con fecha, usuario, dominios y resultado (últimos 40 cambios).

== Notas ==

* Los archivos de otros plugins que se editen vuelven a su versión original si ese plugin se actualiza; la corrección al vuelo lo seguiría cubriendo.
* Al borrar el plugin se eliminan sus respaldos e historial. Descarga antes los respaldos que quieras conservar.
* Para un cambio grande en producción conviene, además, una copia completa de la base de datos desde el hosting.

== Registro de cambios ==

= 1.1.0 =
* functions.php y demás archivos del tema: antes de rendirse, el plugin intenta devolverles el permiso de escritura y, si hay FTP/SSH configurado en wp-config.php, escribirlos con el sistema de archivos de WordPress.
* Nuevo "⚡ Implementar en tiempo real": si el servidor sigue sin dejar editar el tema, se crea una copia corregida del tema en uploads y WordPress carga el código desde ella. El tema original, sus ajustes y Elementor no cambian.
* La copia se valida como PHP antes de usarse y se comprueba que el sitio responda; si responde con error, se revierte sola.
* Si el tema original se actualiza, la copia se pausa automáticamente y aparece un aviso en el escritorio.
* Desactivación de emergencia sin escritorio: borrar wp-content/uploads/tf-migrar-urls/temas/ o crear ahí un archivo DESACTIVAR.

= 1.0.1 =
* Botón para descargar un respaldo antes de cambiar nada. Se puede restaurar después del cambio igual que un "Deshacer".

= 1.0.0 =
* Versión inicial.
