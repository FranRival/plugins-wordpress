HTML Bulk Importer 1.0.0
========================

REQUISITOS
- WordPress 6.0+
- PHP 7.4+
- Extensión PHP DOM habilitada
- Usuario con manage_options y unfiltered_html
- HTML de origen confiable

ESTRUCTURA ESPERADA
El directorio configurado debe contener exactamente esta estructura:
incoming/
  batch-01/
    excel-production/
      daily-production-report/
        index.html

El nombre del segundo nivel es el slug de la categoría.
El nombre del tercer nivel es el slug de la entrada.
Solo se detectan index.html que respeten esos cuatro niveles relativos a incoming.

INSTALACIÓN
1. WordPress > Plugins > Añadir nuevo > Subir plugin.
2. Sube html-bulk-importer.zip, instala y activa.
3. Abre el menú HTML Importer.
4. Configura la ruta absoluta de la carpeta de origen.
5. Escanea, revisa los resultados y selecciona los archivos.
6. Importa. Se procesan hasta 10 archivos por solicitud; pulsa Continuar para procesar la cola restante.

CPANEL
Se recomienda crear una carpeta fuera de public_html, por ejemplo:
  /home/USUARIO/html-importer/incoming
Sustituye USUARIO por el nombre real de la cuenta. Sube ahí la carpeta del lote. PHP debe tener permiso de lectura.
El plugin bloquea directorios ubicados dentro de ABSPATH.

URLS
En Ajustes > Enlaces permanentes configura:
  /%category%/%postname%/
Comprueba que no existan slugs conflictivos. WordPress puede modificar un slug si ya está ocupado.

PROCESAMIENTO
- <body> se guarda como post_content.
- <style> se guarda en metadatos y se imprime en wp_head únicamente en la entrada importada.
- <script> se guarda como etiqueta completa y se imprime en wp_footer únicamente en la entrada importada.
- Se preservan atributos de script como type="module".
- Crea la categoría si no existe.
- Evita duplicados usando la ruta de origen.
- Si una ruta ya existe, se omite. Aunque el HTML haya cambiado, esta versión no actualiza entradas existentes.

LIMITACIONES
- Esta versión está pensada para HTML autocontenido.
- No copia recursos externos (imágenes, CSS o JS enlazados por URL).
- No actualiza entradas existentes ni elimina entradas al borrar archivos.
- No transforma selectores CSS globales para aislarlos del tema.
- El tema debe llamar wp_head() y wp_footer().
- La importación requiere unfiltered_html para evitar que WordPress filtre código activo.

SEGURIDAD
IMPORTANTE: el JavaScript importado se ejecuta en el navegador de cada visitante. Importa solo archivos propios y confiables. Un HTML malicioso puede comprometer a los visitantes y al sitio.
Haz una copia de seguridad de la base de datos antes de usarlo en producción.
