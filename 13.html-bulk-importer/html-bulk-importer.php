<?php
/**
 * Plugin Name: HTML Bulk Importer
 * Description: Importa herramientas HTML autocontenidas como entradas nativas de WordPress.
 * Version: 4.0
 * Requires at least: 6.0
 * Requires PHP: 7.4
 */

if (!defined('ABSPATH')) exit;

final class HBI_HTML_Bulk_Importer {
    const OPT_DIR = 'hbi_source_directory';
    const OPT_H1 = 'hbi_strip_h1';
    const META_SOURCE = '_hbi_source_path';   // ahora: categoria/slug (sin lote)
    const META_HASH = '_hbi_source_hash';
    const META_CSS = '_hbi_css';
    const META_JS = '_hbi_js';
    const META_DESC = '_hbi_meta_description';
    const META_CANON = '_hbi_original_canonical';

    public function __construct() {
        add_action('admin_menu', array($this, 'menu'));
        add_action('admin_post_hbi_save', array($this, 'save'));
        add_action('admin_post_hbi_mkdir', array($this, 'mkdir_action'));
        add_action('admin_post_hbi_upload', array($this, 'upload_zip'));
        add_action('admin_post_hbi_scan', array($this, 'scan'));
        add_action('admin_post_hbi_import', array($this, 'import'));
        add_action('wp_head', array($this, 'output_meta'), 1);
        add_action('wp_head', array($this, 'output_css'), 99);
        add_action('wp_footer', array($this, 'output_js'), 99);
    }

    public static function activate() {
        if (!get_option(self::OPT_DIR)) {
            add_option(self::OPT_DIR, trailingslashit(dirname(untrailingslashit(ABSPATH))) . 'html-importer/incoming');
        }
    }

    private function key($name) {
        return 'hbi_' . $name . '_' . get_current_user_id();
    }

    private function dir() {
        return untrailingslashit(trim((string) get_option(self::OPT_DIR, '')));
    }

    public function menu() {
        add_menu_page('HTML Bulk Importer', 'HTML Importer', 'manage_options', 'html-bulk-importer', array($this, 'page'), 'dashicons-upload', 80);
    }

    private function root() {
        $dir = $this->dir();
        if (!$dir || !is_dir($dir) || !is_readable($dir)) {
            return new WP_Error('hbi_dir', 'El directorio no existe o PHP no puede leerlo: ' . $dir);
        }
        $real = realpath($dir);
        $wp = realpath(ABSPATH);
        if (!$real) return new WP_Error('hbi_realpath', 'No se pudo resolver la ruta.');
        if ($wp && strpos($real . DIRECTORY_SEPARATOR, trailingslashit($wp)) === 0) {
            return new WP_Error('hbi_public', 'Por seguridad, usa una carpeta fuera de public_html / ABSPATH.');
        }
        return $real;
    }

    public function page() {
        if (!current_user_can('manage_options')) return;
        $scan = get_transient($this->key('scan'));
        $queue = get_transient($this->key('queue'));
        $last = get_transient($this->key('last'));
        ?>
        <div class="wrap">
        <h1>HTML Bulk Importer</h1>
        <p><strong>Este plugin no sube archivos desde tu computadora.</strong> Lee carpetas que ya estén dentro de tu hosting y las convierte en entradas de WordPress.</p>
        <ol>
            <li>Sube tus carpetas al hosting: lo más fácil es comprimirlas en un ZIP y usar el cuadro "Subir un ZIP" de abajo (también puedes usar el Administrador de archivos o FTP).</li>
            <li>Pulsa <em>Escanear archivos</em> (paso 2) para ver qué encontró.</li>
            <li>Marca las herramientas y pulsa <em>Importar seleccionados</em> (paso 3).</li>
        </ol>
        <p>Estructura esperada: <code>categoría/slug/index.html</code> (o con una carpeta de lote delante). El nombre de la carpeta de categoría será la categoría y el de la carpeta del slug será la URL de la entrada.</p>
        <?php if (!empty($_GET['hbi_msg'])): ?>
            <div class="notice notice-info is-dismissible"><p><?php echo esc_html(sanitize_text_field(wp_unslash($_GET['hbi_msg']))); ?></p></div>
        <?php endif; ?>
        <?php if (!current_user_can('unfiltered_html')): ?>
            <div class="notice notice-error"><p>El usuario necesita la capacidad <code>unfiltered_html</code> para evitar que WordPress elimine código activo. En Multisite puede requerirse Super Admin.</p></div>
        <?php endif; ?>

        <h2>1. Carpeta del servidor donde están tus HTML</h2>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <?php wp_nonce_field('hbi_save'); ?><input type="hidden" name="action" value="hbi_save">
            <input class="large-text code" name="source_dir" value="<?php echo esc_attr($this->dir()); ?>">
            <p class="description">Es la ruta de una carpeta <strong>dentro de tu hosting</strong> (no de tu computadora). Aquí es donde debes subir tus carpetas de herramientas. Puedes apuntar a la carpeta del lote o a la que la contiene. Debe estar fuera de <code>public_html</code> para que nadie pueda abrir esos archivos desde el navegador.</p>
            <p class="description">Tu WordPress está instalado en: <code><?php echo esc_html(untrailingslashit(ABSPATH)); ?></code><br>
            Ruta sugerida (junto a esa carpeta, no dentro): <code><?php echo esc_html(trailingslashit(dirname(untrailingslashit(ABSPATH))) . 'html-importer/incoming'); ?></code></p>
            <?php $chk = $this->root(); ?>
            <?php if (is_wp_error($chk)): ?>
                <p style="color:#b32d2e"><strong>✘ Problema con esta carpeta:</strong> <?php echo esc_html($chk->get_error_message()); ?></p>
            <?php else: ?>
                <p style="color:#1a7f37"><strong>✔ La carpeta existe y PHP puede leerla.</strong></p>
            <?php endif; ?>
            <p><label><input type="checkbox" name="strip_h1" value="1" <?php checked((int) get_option(self::OPT_H1, 0), 1); ?>> Quitar el primer &lt;h1&gt; del HTML (el tema ya muestra el título de la entrada)</label></p>
            <?php submit_button('Guardar'); ?>
        </form>
        <?php if (is_wp_error($this->root()) && !is_dir($this->dir())): ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <?php wp_nonce_field('hbi_mkdir'); ?><input type="hidden" name="action" value="hbi_mkdir">
            <p class="description">¿La carpeta no existe? Primero guarda la ruta de arriba y luego pulsa este botón para crearla automáticamente.</p>
            <?php submit_button('Crear esta carpeta en el servidor', 'secondary'); ?>
        </form>
        <?php endif; ?>

        <hr><h2>Subir un ZIP desde tu computadora</h2>
        <form method="post" enctype="multipart/form-data" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <?php wp_nonce_field('hbi_upload'); ?><input type="hidden" name="action" value="hbi_upload">
            <p class="description">Comprime en ZIP la carpeta del lote (por ejemplo <code>production-batch-01</code>) y súbela aquí. El plugin la descomprime en la carpeta del paso 1 y solo conserva los <code>index.html</code>. Máximo permitido por tu hosting: <strong><?php echo esc_html(size_format(wp_max_upload_size())); ?></strong>.</p>
            <input type="file" name="zipfile" accept=".zip" required>
            <?php submit_button('Subir y descomprimir ZIP', 'secondary'); ?>
        </form>

        <hr><h2>2. Escanear</h2>
        <p class="description">Busca los <code>index.html</code> dentro de la carpeta anterior. No importa nada todavía: solo te muestra la lista.</p>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <?php wp_nonce_field('hbi_scan'); ?><input type="hidden" name="action" value="hbi_scan">
            <?php submit_button('Escanear archivos', 'primary'); ?>
        </form>

        <?php if (is_array($scan)): ?>
            <hr><h2>3. Archivos encontrados: <?php echo count($scan); ?></h2>
            <?php if (!$scan): ?><p>No se encontraron archivos. Se necesita al menos <code>categoría/slug/index.html</code> dentro del directorio.</p><?php else: ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php wp_nonce_field('hbi_import'); ?><input type="hidden" name="action" value="hbi_import">
                <p><button type="button" class="button" onclick="document.querySelectorAll('.hbi-check').forEach(e=>e.checked=true)">Seleccionar todos</button>
                <button type="button" class="button" onclick="document.querySelectorAll('.hbi-check').forEach(e=>e.checked=false)">Ninguno</button></p>
                <table class="widefat striped"><thead><tr><th></th><th>Título / archivo</th><th>Categoría</th><th>Estado</th><th>Tamaño</th></tr></thead><tbody>
                <?php foreach ($scan as $i => $item): ?>
                    <tr>
                    <td><input class="hbi-check" type="checkbox" name="selected[]" value="<?php echo (int)$i; ?>" <?php checked(empty($item['existing_id']) && empty($item['error'])); ?>></td>
                    <td><strong><?php echo esc_html($item['title']); ?></strong><br><code><?php echo esc_html($item['tool_slug']); ?></code><br><small><?php echo esc_html($item['relative']); ?></small></td>
                    <td><?php echo esc_html($item['category']); ?></td>
                    <td><?php echo esc_html($item['error'] ?: ($item['existing_id'] ? ($item['changed'] ? 'Ya importada; archivo modificado' : 'Ya importada') : 'Nueva')); ?></td>
                    <td><?php echo esc_html(size_format($item['size'])); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody></table>
                <p class="description">Se procesan 10 archivos por solicitud. Los ya importados se omiten y no se sobrescriben.</p>
                <?php submit_button('Importar seleccionados', 'primary'); ?>
            </form><?php endif; ?>
        <?php endif; ?>

        <?php if (is_array($queue) && $queue): ?>
            <hr><h2>Importación pendiente: <?php echo count($queue); ?> archivos</h2>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php wp_nonce_field('hbi_import'); ?><input type="hidden" name="action" value="hbi_import"><input type="hidden" name="continue_queue" value="1">
                <?php submit_button('Continuar con los siguientes 10', 'primary'); ?>
            </form>
        <?php endif; ?>

        <?php if (is_array($last) && $last): ?>
            <hr><h2>Último resultado</h2>
            <table class="widefat striped"><thead><tr><th>Archivo</th><th>Resultado</th><th>Detalle</th></tr></thead><tbody>
            <?php foreach ($last as $r): ?><tr><td><code><?php echo esc_html($r['file']); ?></code></td><td><?php echo esc_html($r['status']); ?></td><td><?php echo esc_html($r['message']); ?></td></tr><?php endforeach; ?>
            </tbody></table>
        <?php endif; ?>
        <hr><h2>Notas</h2><ul>
        <li>Importa únicamente HTML propio y confiable: JavaScript se ejecutará para los visitantes.</li>
        <li>Solo se importa el contenido del &lt;body&gt;. Del &lt;head&gt; se conserva el título (título de la entrada), la meta description (extracto y SEO) y los &lt;style&gt;/&lt;script&gt;. El canonical se compara con el permalink real y se avisa si no coincide.</li>
        <li>Los &lt;link rel="stylesheet"&gt; y fuentes externas del head no se copian. Los &lt;script src&gt; dentro del body sí se conservan.</li>
        <li>Se evita duplicar: la identidad de cada herramienta es <code>categoría/slug</code>, sin importar el lote.</li>
        <li>El tema debe ejecutar <code>wp_head()</code> y <code>wp_footer()</code>.</li>
        <li>Haz una copia de seguridad antes de importar en producción.</li>
        </ul></div>
        <?php
    }

    public function save() {
        if (!current_user_can('manage_options')) wp_die('No autorizado');
        check_admin_referer('hbi_save');
        $dir = isset($_POST['source_dir']) ? trim(sanitize_text_field(wp_unslash($_POST['source_dir']))) : '';
        if (!$dir || substr($dir, 0, 1) !== '/') wp_die('La ruta debe ser absoluta.');
        update_option(self::OPT_DIR, untrailingslashit($dir), false);
        update_option(self::OPT_H1, !empty($_POST['strip_h1']) ? 1 : 0, false);
        $this->redirect('Configuración guardada.');
    }

    public function upload_zip() {
        if (!current_user_can('manage_options')) wp_die('No autorizado');
        check_admin_referer('hbi_upload');

        if (!class_exists('ZipArchive')) $this->redirect('Error: la extensión PHP ZipArchive no está habilitada en el hosting.');
        $root = $this->root();
        if (is_wp_error($root)) $this->redirect('Error: ' . $root->get_error_message());

        if (empty($_FILES['zipfile']) || !isset($_FILES['zipfile']['error']) || $_FILES['zipfile']['error'] !== UPLOAD_ERR_OK) {
            $this->redirect('Error al subir el archivo. Puede superar el límite de subida del hosting (upload_max_filesize).');
        }
        $name = isset($_FILES['zipfile']['name']) ? sanitize_file_name(wp_unslash($_FILES['zipfile']['name'])) : '';
        $tmp = isset($_FILES['zipfile']['tmp_name']) ? $_FILES['zipfile']['tmp_name'] : '';
        if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'zip' || !$tmp || !is_uploaded_file($tmp)) {
            $this->redirect('El archivo debe ser un .zip');
        }

        $zip = new ZipArchive();
        if ($zip->open($tmp) !== true) $this->redirect('No se pudo abrir el ZIP. ¿Está dañado?');

        $max_files = 2000;
        $max_each = 10 * 1024 * 1024;
        $max_total = 50 * 1024 * 1024;
        if ($zip->numFiles > 20000) { $zip->close(); $this->redirect('El ZIP tiene demasiados archivos.'); }

        $extracted = 0; $ignored = 0; $total = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if (!$stat) continue;
            $entry = str_replace('\\', '/', $stat['name']);
            if (substr($entry, -1) === '/') continue; // carpeta

            // Solo se extraen archivos index.html con estructura válida
            $parts = array_values(array_filter(explode('/', $entry), 'strlen'));
            $n = count($parts);
            $bad = false;
            foreach ($parts as $seg) {
                if ($seg === '.' || $seg === '..' || strpos($seg, "\0") !== false || strpos($seg, ':') !== false) { $bad = true; break; }
            }
            if ($bad || $parts[0] === '__MACOSX' || strtolower($parts[$n-1]) !== 'index.html' || $n < 3 || $n > 4) { $ignored++; continue; }
            if ($stat['size'] > $max_each) { $ignored++; continue; }
            if ($extracted >= $max_files) { $ignored++; continue; }
            $total += $stat['size'];
            if ($total > $max_total) { $zip->close(); $this->redirect('El contenido del ZIP supera 50 MB descomprimido. Súbelo en partes.'); }

            // Normalizar nombres de carpeta como slugs para evitar caracteres raros
            $clean = array();
            for ($k = 0; $k < $n - 1; $k++) $clean[] = sanitize_title($parts[$k]);
            if (in_array('', $clean, true)) { $ignored++; continue; }
            $clean[] = 'index.html';
            $rel = implode('/', $clean);
            $target = $root . '/' . $rel;

            $data = $zip->getFromIndex($i);
            if ($data === false) { $ignored++; continue; }
            if (!wp_mkdir_p(dirname($target))) { $ignored++; continue; }
            if (file_put_contents($target, $data) === false) { $ignored++; continue; }
            $extracted++;
        }
        $zip->close();

        if ($extracted === 0) {
            $this->redirect('No se extrajo ningún index.html. Revisa que el ZIP tenga la estructura categoría/slug/index.html (o lote/categoría/slug/index.html). Ignorados: ' . $ignored);
        }
        $this->redirect('ZIP procesado. index.html extraídos: ' . $extracted . '. Ignorados: ' . $ignored . '. Ahora pulsa "Escanear archivos".');
    }

    public function mkdir_action() {
        if (!current_user_can('manage_options')) wp_die('No autorizado');
        check_admin_referer('hbi_mkdir');
        $dir = $this->dir();
        if (!$dir || substr($dir, 0, 1) !== '/') wp_die('La ruta guardada no es válida.');
        $wp = untrailingslashit(ABSPATH);
        if (strpos(trailingslashit($dir), trailingslashit($wp)) === 0) {
            wp_die('Por seguridad, la carpeta no puede estar dentro de la carpeta de WordPress.');
        }
        if (is_dir($dir)) $this->redirect('La carpeta ya existe: ' . $dir);
        if (wp_mkdir_p($dir) && is_dir($dir)) $this->redirect('Carpeta creada: ' . $dir);
        $this->redirect('No se pudo crear la carpeta. Créala a mano en el Administrador de archivos: ' . $dir);
    }

    private function parse($file) {
        $raw = file_get_contents($file);
        if ($raw === false || trim($raw) === '') return new WP_Error('hbi_empty', 'Archivo vacío o ilegible.');
        if (strlen($raw) > 10 * 1024 * 1024) return new WP_Error('hbi_size', 'El archivo supera 10 MB.');
        if (!class_exists('DOMDocument')) return new WP_Error('hbi_dom', 'La extensión PHP DOM no está habilitada en el hosting.');

        $old = libxml_use_internal_errors(true);
        $dom = new DOMDocument('1.0', 'UTF-8');
        $ok = $dom->loadHTML('<?xml encoding="UTF-8">' . $raw, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($old);
        if (!$ok) return new WP_Error('hbi_parse', 'No se pudo analizar el HTML.');

        $xp = new DOMXPath($dom);

        // Título
        $title = '';
        $titles = $xp->query('//title');
        if ($titles && $titles->length) $title = trim($titles->item(0)->textContent);
        if (!$title) {
            $h1 = $xp->query('//body//h1');
            if ($h1 && $h1->length) $title = trim($h1->item(0)->textContent);
        }

        // Meta description y canonical (del head)
        $desc = '';
        $n = $xp->query('//meta[translate(@name,"DESCRIPTION","description")="description"]/@content');
        if ($n && $n->length) $desc = trim($n->item(0)->nodeValue);
        $canon = '';
        $n = $xp->query('//link[translate(@rel,"CANONICAL","canonical")="canonical"]/@href');
        if ($n && $n->length) $canon = trim($n->item(0)->nodeValue);

        // CSS
        $css = array();
        $nodes = $xp->query('//style');
        if ($nodes) {
            $remove = array();
            foreach ($nodes as $node) { $css[] = $node->textContent; $remove[] = $node; }
            foreach ($remove as $node) $node->parentNode->removeChild($node);
        }

        // JS
        $js = array();
        $nodes = $xp->query('//script');
        if ($nodes) {
            $remove = array();
            foreach ($nodes as $node) { $js[] = $dom->saveHTML($node); $remove[] = $node; }
            foreach ($remove as $node) $node->parentNode->removeChild($node);
        }

        $body = $dom->getElementsByTagName('body')->item(0);
        if (!$body) return new WP_Error('hbi_body', 'El HTML no contiene body.');

        // Quitar primer h1 (opcional) para evitar título duplicado
        if ((int) get_option(self::OPT_H1, 0) === 1) {
            $h1s = $body->getElementsByTagName('h1');
            if ($h1s->length) {
                $h = $h1s->item(0);
                $h->parentNode->removeChild($h);
            }
        }

        $content = '';
        foreach ($body->childNodes as $child) $content .= $dom->saveHTML($child);
        $content = preg_replace('/^\s*<\?xml[^>]+\?>/i', '', $content);
        $title = sanitize_text_field(html_entity_decode($title, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if (!$title) $title = 'Imported HTML';
        $desc = sanitize_text_field(html_entity_decode($desc, ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        return array(
            'title'=>$title, 'content'=>trim($content), 'css'=>implode("\n\n",$css), 'js'=>implode("\n\n",$js),
            'desc'=>$desc, 'canonical'=>esc_url_raw($canon), 'hash'=>hash('sha256',$raw)
        );
    }

    public function scan() {
        if (!current_user_can('manage_options')) wp_die('No autorizado');
        check_admin_referer('hbi_scan');
        $root = $this->root();
        if (is_wp_error($root)) wp_die(esc_html($root->get_error_message()));

        $out = array();
        $seen = array();
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $fi) {
            if (!$fi->isFile() || strtolower($fi->getFilename()) !== 'index.html') continue;
            $real = realpath($fi->getPathname());
            if (!$real || strpos($real, trailingslashit($root)) !== 0) continue;
            $relative = ltrim(str_replace('\\','/',substr($real,strlen($root))),'/');
            $p = explode('/',$relative);
            $n = count($p);
            // Acepta categoria/slug/index.html (3) o lote/categoria/slug/index.html (4)
            if ($n < 3 || $n > 4) continue;
            $cat = sanitize_title($p[$n-3]);
            $slug = sanitize_title($p[$n-2]);
            if (!$cat || !$slug) continue;
            $key = $cat . '/' . $slug;

            $parsed = $this->parse($real);
            $existing = $this->find_source($key);
            $hash = is_wp_error($parsed) ? '' : $parsed['hash'];
            $oldhash = $existing ? get_post_meta($existing,self::META_HASH,true) : '';

            $error = is_wp_error($parsed) ? $parsed->get_error_message() : '';
            if (!$error && isset($seen[$key])) $error = 'Duplicado: ya aparece en ' . $seen[$key];
            if (!isset($seen[$key])) $seen[$key] = $relative;

            $out[] = array(
                'absolute'=>$real, 'relative'=>$relative, 'key'=>$key, 'category'=>$cat, 'tool_slug'=>$slug,
                'title'=>is_wp_error($parsed) ? ucwords(str_replace('-',' ',$slug)) : $parsed['title'],
                'size'=>(int)$fi->getSize(), 'existing_id'=>$existing,
                'changed'=>($existing && $oldhash && $hash && !hash_equals($oldhash,$hash)),
                'error'=>$error
            );
        }
        usort($out,function($a,$b){return strcmp($a['key'],$b['key']);});
        set_transient($this->key('scan'),$out,HOUR_IN_SECONDS);
        delete_transient($this->key('queue'));
        $this->redirect('Escaneo terminado. Archivos detectados: '.count($out));
    }

    private function find_source($key) {
        $q = new WP_Query(array(
            'post_type'=>'post','post_status'=>array('publish','draft','pending','private','future'),
            'posts_per_page'=>1,'fields'=>'ids','no_found_rows'=>true,
            'meta_key'=>self::META_SOURCE,'meta_value'=>$key
        ));
        return !empty($q->posts[0]) ? (int)$q->posts[0] : 0;
    }

    private function category_id($slug) {
        $term = get_term_by('slug',$slug,'category');
        if ($term && !is_wp_error($term)) return (int)$term->term_id;
        $name = ucwords(str_replace(array('-','_'),' ',$slug));
        $new = wp_insert_term($name,'category',array('slug'=>$slug));
        if (is_wp_error($new)) {
            if ($new->get_error_code()==='term_exists') return (int)$new->get_error_data();
            return $new;
        }
        return (int)$new['term_id'];
    }

    private function import_one($item) {
        $label = $item['relative'];
        if ($item['error']) return array('file'=>$label,'status'=>'Error','message'=>$item['error']);
        $root = $this->root();
        if (is_wp_error($root)) return array('file'=>$label,'status'=>'Error','message'=>$root->get_error_message());
        $file = realpath($item['absolute']);
        if (!$file || strpos($file,trailingslashit($root))!==0 || !is_file($file)) return array('file'=>$label,'status'=>'Error','message'=>'Archivo no encontrado o fuera de la carpeta permitida.');
        $existing = $this->find_source($item['key']);
        if ($existing) return array('file'=>$label,'status'=>'Omitido','message'=>'Ya existe como entrada #'.$existing.'. No se sobrescribió.');

        $data = $this->parse($file);
        if (is_wp_error($data)) return array('file'=>$label,'status'=>'Error','message'=>$data->get_error_message());
        $cat_id = $this->category_id($item['category']);
        if (is_wp_error($cat_id)) return array('file'=>$label,'status'=>'Error','message'=>$cat_id->get_error_message());

        // Bloque HTML personalizado: evita wpautop / wptexturize
        $content = "<!-- wp:html -->\n<div class=\"hbi-tool\">\n" . $data['content'] . "\n</div>\n<!-- /wp:html -->";

        $meta = array(
            self::META_SOURCE=>$item['key'], self::META_HASH=>$data['hash'],
            self::META_CSS=>$data['css'], self::META_JS=>$data['js'],
            self::META_DESC=>$data['desc'], self::META_CANON=>$data['canonical']
        );
        if ($data['desc'] !== '') {
            $meta['_yoast_wpseo_metadesc'] = $data['desc'];   // Yoast SEO
            $meta['rank_math_description'] = $data['desc'];   // Rank Math
        }

        $post = array(
            'post_title'=>$data['title'],'post_name'=>$item['tool_slug'],'post_content'=>$content,
            'post_excerpt'=>$data['desc'],
            'post_status'=>'publish','post_type'=>'post','post_category'=>array((int)$cat_id),
            'meta_input'=>$meta
        );
        $id = wp_insert_post(wp_slash($post),true);
        if (is_wp_error($id)) return array('file'=>$label,'status'=>'Error','message'=>$id->get_error_message());

        $actual = get_post_field('post_name',$id);
        $link = get_permalink($id);
        $msg = 'Entrada #'.$id.' creada. ';
        $msg .= ($actual===$item['tool_slug']) ? 'URL: '.$link : 'Aviso: slug ajustado por WordPress a '.$actual.' por conflicto. URL: '.$link;
        if ($data['canonical'] && untrailingslashit($data['canonical']) !== untrailingslashit($link)) {
            $msg .= ' | AVISO canonical: el HTML decía '.$data['canonical'].' pero WordPress publicó '.$link.' (revisa permalinks).';
        }
        return array('file'=>$label,'status'=>'Importado','message'=>$msg);
    }

    public function import() {
        if (!current_user_can('manage_options') || !current_user_can('unfiltered_html')) wp_die('No autorizado o falta unfiltered_html.');
        check_admin_referer('hbi_import');
        if (!empty($_POST['continue_queue'])) {
            $queue = get_transient($this->key('queue'));
            if (!is_array($queue)) $queue = array();
        } else {
            $scan = get_transient($this->key('scan'));
            $selected = isset($_POST['selected']) ? array_map('absint',(array)wp_unslash($_POST['selected'])) : array();
            $queue = array();
            if (is_array($scan)) foreach ($selected as $i) if (isset($scan[$i])) $queue[]=$scan[$i];
        }
        $chunk = array_splice($queue,0,10);
        $results = array();
        foreach ($chunk as $item) $results[]=$this->import_one($item);
        set_transient($this->key('last'),$results,DAY_IN_SECONDS);
        if ($queue) set_transient($this->key('queue'),$queue,DAY_IN_SECONDS);
        else delete_transient($this->key('queue'));
        $this->redirect('Lote procesado: '.count($results).' archivo(s). Pendientes: '.count($queue));
    }

    private function is_hbi_post() {
        if (!is_singular('post')) return 0;
        $id = get_queried_object_id();
        return ($id && get_post_meta($id,self::META_SOURCE,true)) ? (int)$id : 0;
    }

    public function output_meta() {
        $id = $this->is_hbi_post();
        if (!$id) return;
        // Si hay un plugin SEO activo, él se encarga de la meta description
        if (defined('WPSEO_VERSION') || class_exists('RankMath') || defined('AIOSEO_VERSION') || defined('SEOPRESS_VERSION')) return;
        $desc = get_post_meta($id,self::META_DESC,true);
        if ($desc !== '') echo "\n<meta name=\"description\" content=\"".esc_attr($desc)."\">\n";
    }

    public function output_css() {
        $id = $this->is_hbi_post();
        if (!$id) return;
        $css = get_post_meta($id,self::META_CSS,true);
        if ($css !== '') echo "\n<style id=\"hbi-css-".$id."\">\n".$css."\n</style>\n";
    }

    public function output_js() {
        $id = $this->is_hbi_post();
        if (!$id) return;
        $js = get_post_meta($id,self::META_JS,true);
        if ($js !== '') echo "\n<!-- HTML Bulk Importer scripts for post ".$id." -->\n".$js."\n";
    }

    private function redirect($message) {
        wp_safe_redirect(add_query_arg(array('page'=>'html-bulk-importer','hbi_msg'=>$message),admin_url('admin.php')));
        exit;
    }
}

register_activation_hook(__FILE__, array('HBI_HTML_Bulk_Importer','activate'));
new HBI_HTML_Bulk_Importer();