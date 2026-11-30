<?php
/**
 * Plugin Name: HTML Bulk Importer
 * Description: Importa herramientas HTML autocontenidas como entradas nativas de WordPress.
 * Version: 1.0.0
 * Requires at least: 6.0
 * Requires PHP: 7.4
 */

if (!defined('ABSPATH')) exit;

final class HBI_HTML_Bulk_Importer {
    const OPT_DIR = 'hbi_source_directory';
    const META_SOURCE = '_hbi_source_path';
    const META_HASH = '_hbi_source_hash';
    const META_CSS = '_hbi_css';
    const META_JS = '_hbi_js';

    public function __construct() {
        add_action('admin_menu', array($this, 'menu'));
        add_action('admin_post_hbi_save', array($this, 'save'));
        add_action('admin_post_hbi_scan', array($this, 'scan'));
        add_action('admin_post_hbi_import', array($this, 'import'));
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
        <p>Importa archivos con estructura <code>lote/categoría/slug/index.html</code> como entradas normales de WordPress.</p>
        <?php if (!empty($_GET['hbi_msg'])): ?>
            <div class="notice notice-info is-dismissible"><p><?php echo esc_html(sanitize_text_field(wp_unslash($_GET['hbi_msg']))); ?></p></div>
        <?php endif; ?>
        <?php if (!current_user_can('unfiltered_html')): ?>
            <div class="notice notice-error"><p>El usuario necesita la capacidad <code>unfiltered_html</code> para evitar que WordPress elimine código activo. En Multisite puede requerirse Super Admin.</p></div>
        <?php endif; ?>

        <h2>1. Directorio de origen</h2>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <?php wp_nonce_field('hbi_save'); ?><input type="hidden" name="action" value="hbi_save">
            <input class="large-text code" name="source_dir" value="<?php echo esc_attr($this->dir()); ?>">
            <p class="description">Ejemplo: <code>/home/USUARIO/html-importer/incoming</code>. Recomendado fuera de public_html.</p>
            <?php submit_button('Guardar directorio'); ?>
        </form>

        <hr><h2>2. Escanear</h2>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <?php wp_nonce_field('hbi_scan'); ?><input type="hidden" name="action" value="hbi_scan">
            <?php submit_button('Escanear archivos', 'primary'); ?>
        </form>

        <?php if (is_array($scan)): ?>
            <hr><h2>3. Archivos encontrados: <?php echo count($scan); ?></h2>
            <?php if (!$scan): ?><p>No se encontraron archivos con la estructura esperada.</p><?php else: ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php wp_nonce_field('hbi_import'); ?><input type="hidden" name="action" value="hbi_import">
                <p><button type="button" class="button" onclick="document.querySelectorAll('.hbi-check').forEach(e=>e.checked=true)">Seleccionar todos</button>
                <button type="button" class="button" onclick="document.querySelectorAll('.hbi-check').forEach(e=>e.checked=false)">Ninguno</button></p>
                <table class="widefat striped"><thead><tr><th></th><th>Título / archivo</th><th>Categoría</th><th>Estado</th><th>Tamaño</th></tr></thead><tbody>
                <?php foreach ($scan as $i => $item): ?>
                    <tr>
                    <td><input class="hbi-check" type="checkbox" name="selected[]" value="<?php echo (int)$i; ?>" <?php checked(empty($item['existing_id'])); ?>></td>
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
        <li>Esta versión conserva CSS y JS integrados. No copia imágenes, CSS ni JS externos referenciados por URL.</li>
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
        $this->redirect('Directorio guardado.');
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
        $title = '';
        $titles = $xp->query('//title');
        if ($titles && $titles->length) $title = trim($titles->item(0)->textContent);
        if (!$title) {
            $h1 = $xp->query('//body//h1');
            if ($h1 && $h1->length) $title = trim($h1->item(0)->textContent);
        }

        $css = array();
        $nodes = $xp->query('//style');
        if ($nodes) {
            $remove = array();
            foreach ($nodes as $node) { $css[] = $node->textContent; $remove[] = $node; }
            foreach ($remove as $node) $node->parentNode->removeChild($node);
        }

        $js = array();
        $nodes = $xp->query('//script');
        if ($nodes) {
            $remove = array();
            foreach ($nodes as $node) { $js[] = $dom->saveHTML($node); $remove[] = $node; }
            foreach ($remove as $node) $node->parentNode->removeChild($node);
        }

        $body = $dom->getElementsByTagName('body')->item(0);
        if (!$body) return new WP_Error('hbi_body', 'El HTML no contiene body.');
        $content = '';
        foreach ($body->childNodes as $child) $content .= $dom->saveHTML($child);
        $content = preg_replace('/^\s*<\?xml[^>]+\?>/i', '', $content);
        $title = sanitize_text_field(html_entity_decode($title, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if (!$title) $title = 'Imported HTML';

        return array('title'=>$title, 'content'=>trim($content), 'css'=>implode("\n\n",$css), 'js'=>implode("\n\n",$js), 'hash'=>hash('sha256',$raw));
    }

    public function scan() {
        if (!current_user_can('manage_options')) wp_die('No autorizado');
        check_admin_referer('hbi_scan');
        $root = $this->root();
        if (is_wp_error($root)) wp_die(esc_html($root->get_error_message()));

        $out = array();
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $fi) {
            if (!$fi->isFile() || strtolower($fi->getFilename()) !== 'index.html') continue;
            $real = realpath($fi->getPathname());
            if (!$real || strpos($real, trailingslashit($root)) !== 0) continue;
            $relative = ltrim(str_replace('\\','/',substr($real,strlen($root))),'/');
            $p = explode('/',$relative);
            if (count($p)!==4 || strtolower($p[3])!=='index.html') continue;
            $cat = sanitize_title($p[1]); $slug = sanitize_title($p[2]);
            if (!$cat || !$slug) continue;
            $parsed = $this->parse($real);
            $existing = $this->find_source($relative);
            $hash = is_wp_error($parsed) ? '' : $parsed['hash'];
            $oldhash = $existing ? get_post_meta($existing,self::META_HASH,true) : '';
            $out[] = array(
                'absolute'=>$real, 'relative'=>$relative, 'category'=>$cat, 'tool_slug'=>$slug,
                'title'=>is_wp_error($parsed) ? ucwords(str_replace('-',' ',$slug)) : $parsed['title'],
                'size'=>(int)$fi->getSize(), 'existing_id'=>$existing,
                'changed'=>($existing && $oldhash && $hash && !hash_equals($oldhash,$hash)),
                'error'=>is_wp_error($parsed) ? $parsed->get_error_message() : ''
            );
        }
        usort($out,function($a,$b){return strcmp($a['relative'],$b['relative']);});
        set_transient($this->key('scan'),$out,HOUR_IN_SECONDS);
        delete_transient($this->key('queue'));
        $this->redirect('Escaneo terminado. Archivos detectados: '.count($out));
    }

    private function find_source($relative) {
        $q = new WP_Query(array(
            'post_type'=>'post','post_status'=>array('publish','draft','pending','private','future'),
            'posts_per_page'=>1,'fields'=>'ids','no_found_rows'=>true,
            'meta_key'=>self::META_SOURCE,'meta_value'=>$relative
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
        if ($item['error']) return array('file'=>$item['relative'],'status'=>'Error','message'=>$item['error']);
        $root = $this->root();
        if (is_wp_error($root)) return array('file'=>$item['relative'],'status'=>'Error','message'=>$root->get_error_message());
        $file = realpath($item['absolute']);
        if (!$file || strpos($file,trailingslashit($root))!==0 || !is_file($file)) return array('file'=>$item['relative'],'status'=>'Error','message'=>'Archivo no encontrado o fuera de la carpeta permitida.');
        $existing = $this->find_source($item['relative']);
        if ($existing) return array('file'=>$item['relative'],'status'=>'Omitido','message'=>'Ya existe como entrada #'.$existing.'. No se sobrescribió.');

        $data = $this->parse($file);
        if (is_wp_error($data)) return array('file'=>$item['relative'],'status'=>'Error','message'=>$data->get_error_message());
        $cat_id = $this->category_id($item['category']);
        if (is_wp_error($cat_id)) return array('file'=>$item['relative'],'status'=>'Error','message'=>$cat_id->get_error_message());

        $post = array(
            'post_title'=>$data['title'],'post_name'=>$item['tool_slug'],'post_content'=>$data['content'],
            'post_status'=>'publish','post_type'=>'post','post_category'=>array((int)$cat_id),
            'meta_input'=>array(
                self::META_SOURCE=>$item['relative'], self::META_HASH=>$data['hash'],
                self::META_CSS=>$data['css'], self::META_JS=>$data['js']
            )
        );
        $id = wp_insert_post(wp_slash($post),true);
        if (is_wp_error($id)) return array('file'=>$item['relative'],'status'=>'Error','message'=>$id->get_error_message());
        $actual = get_post_field('post_name',$id);
        $msg = 'Entrada #'.$id.' creada. ';
        $msg .= ($actual===$item['tool_slug']) ? 'URL: '.get_permalink($id) : 'Aviso: slug ajustado por WordPress a '.$actual.' por conflicto.';
        return array('file'=>$item['relative'],'status'=>'Importado','message'=>$msg);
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

    public function output_css() {
        if (!is_singular('post')) return;
        $id = get_queried_object_id();
        if (!$id || !get_post_meta($id,self::META_SOURCE,true)) return;
        $css = get_post_meta($id,self::META_CSS,true);
        if ($css !== '') echo "\n<style id=\"hbi-css-".(int)$id."\">\n".$css."\n</style>\n";
    }

    public function output_js() {
        if (!is_singular('post')) return;
        $id = get_queried_object_id();
        if (!$id || !get_post_meta($id,self::META_SOURCE,true)) return;
        $js = get_post_meta($id,self::META_JS,true);
        if ($js !== '') echo "\n<!-- HTML Bulk Importer scripts for post ".(int)$id." -->\n".$js."\n";
    }

    private function redirect($message) {
        wp_safe_redirect(add_query_arg(array('page'=>'html-bulk-importer','hbi_msg'=>rawurlencode($message)),admin_url('admin.php')));
        exit;
    }
}

register_activation_hook(__FILE__, array('HBI_HTML_Bulk_Importer','activate'));
new HBI_HTML_Bulk_Importer();
