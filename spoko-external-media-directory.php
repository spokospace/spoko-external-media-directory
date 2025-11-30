<?php
/**
 * Plugin Name: SPOKO External Media Directory
 * Description: Changes WordPress media upload directory to external location and optimizes media library performance
 * Version: 1.2
 * Author: spoko.space
 * Author URI: https://spoko.space
 * Requires at least: 5.0
 * Requires PHP: 8.4
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

declare(strict_types=1);

namespace SPOKO\ExternalMedia;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

// Check PHP version
if (version_compare(PHP_VERSION, '8.3', '<')) {
    add_action('admin_notices', function(): void {
        echo '<div class="error"><p>SPOKO External Media Directory requires PHP 8.3 or higher.</p></div>';
    });
    return;
}

class External_Media_Directory {
    private const OPTION_NAME = 'spoko_external_media_settings';
    private const LOG_FILE = WP_CONTENT_DIR . '/external-media.log';

    private array $settings;
    private static ?self $instance = null;
    private ?FTP_Handler $ftp = null;

    private function __construct() {
        $this->settings = get_option(self::OPTION_NAME, [
            'upload_url' => '',
            'ftp_host' => '',
            'ftp_user' => '',
            'ftp_pass' => '',
            'ftp_port' => 21,
            'ftp_path' => '/',
            'ftp_ssl' => false,
            'ftp_passive' => true,
            'items_per_page' => 20,
            'enable_webp' => true,
            'enable_avif' => true,
            'use_cdn' => false,
            'cdn_url' => '',
            'cdn_directory' => '',
        ]);
    }

    public static function init(): void {
        if (self::$instance === null) {
            self::$instance = new self();
            self::$instance->setup_hooks();
        }
    }

    private function setup_hooks(): void {
        // Admin settings - always register regardless of FTP validation
        add_action('admin_menu', [$this, 'add_settings_page']);
        add_action('admin_init', [$this, 'register_settings']);

        // AJAX handler for FTP connection test
        add_action('wp_ajax_spoko_test_ftp', [$this, 'ajax_test_ftp_connection']);

        // Validate FTP configuration
        if (!$this->is_ftp_configured()) {
            add_action('admin_notices', function(): void {
                echo '<div class="notice notice-warning"><p>SPOKO External Media: FTP not configured. Please configure it in <a href="' . admin_url('options-general.php?page=external-media-settings') . '">Settings → External Media</a>.</p></div>';
            });
            return;
        }

        // Media handling - use local temp dir, then upload to FTP
        add_filter('upload_dir', [$this, 'modify_upload_directory']);
        add_filter('wp_get_attachment_url', [$this, 'modify_attachment_url'], 10, 2);
        add_filter('wp_get_attachment_url', [$this, 'maybe_serve_webp'], 20, 2);

        // Upload to FTP after WordPress processes the file
        add_filter('wp_handle_upload', [$this, 'upload_to_ftp'], 10, 2);

        // Media library pagination
        add_filter('media_library_months_with_files', [$this, 'modify_media_months']);
        add_filter('posts_clauses', [$this, 'modify_attachments_query'], 10, 2);
        add_filter('posts_pre_query', [$this, 'pre_get_attachments'], 10, 2);

        // Admin scripts
        add_action('admin_enqueue_scripts', [$this, 'enqueue_scripts']);

        // Image optimization
        add_filter('wp_handle_upload_prefilter', [$this, 'pre_upload_optimization']);
        add_action('add_attachment', [$this, 'generate_image_variants']);
    }

    private function is_ftp_configured(): bool {
        return !empty($this->settings['ftp_host']) &&
               !empty($this->settings['ftp_user']) &&
               !empty($this->settings['ftp_pass']) &&
               !empty($this->settings['upload_url']);
    }

    private function get_ftp(): ?FTP_Handler {
        if ($this->ftp === null && $this->is_ftp_configured()) {
            $this->ftp = new FTP_Handler(
                $this->settings['ftp_host'],
                $this->settings['ftp_user'],
                $this->settings['ftp_pass'],
                (int) $this->settings['ftp_port'],
                (bool) $this->settings['ftp_ssl'],
                (bool) $this->settings['ftp_passive']
            );
        }
        return $this->ftp;
    }

    public function modify_upload_directory(array $uploads): array {
        // Keep local path for WordPress processing, but change URL to external
        $uploads['baseurl'] = $this->settings['upload_url'];
        $uploads['url'] = $uploads['baseurl'] . $uploads['subdir'];

        // Apply CDN if configured
        if ($this->settings['use_cdn'] && !empty($this->settings['cdn_url'])) {
            $uploads['url'] = $this->maybe_use_cdn($uploads['url']);
        }

        return $uploads;
    }

    public function modify_attachment_url(string $url, int $attachment_id): string {
        // Replace local URL with external URL
        $upload_dir = wp_upload_dir();
        $local_baseurl = str_replace($this->settings['upload_url'], $upload_dir['baseurl'], $url);

        return $url;
    }

    public function upload_to_ftp(array $upload, string $context): array {
        if (isset($upload['error']) && $upload['error']) {
            return $upload;
        }

        $ftp = $this->get_ftp();
        if (!$ftp) {
            $upload['error'] = 'FTP connection not available';
            return $upload;
        }

        try {
            $local_file = $upload['file'];
            $upload_dir = wp_upload_dir();

            // Calculate remote path
            $relative_path = str_replace($upload_dir['basedir'], '', $local_file);
            $relative_path = ltrim($relative_path, '/\\');
            $remote_path = rtrim($this->settings['ftp_path'], '/') . '/' . $relative_path;

            // Ensure remote directory exists
            $remote_dir = dirname($remote_path);
            if (!$ftp->mkdir_recursive($remote_dir)) {
                $this->log_error("Failed to create FTP directory: {$remote_dir}");
            }

            // Upload file
            if (!$ftp->upload($local_file, $remote_path)) {
                $upload['error'] = 'Failed to upload file to FTP server';
                $this->log_error("FTP upload failed: {$local_file} -> {$remote_path}");
                return $upload;
            }

            $this->log_error("FTP upload success: {$remote_path}");

        } catch (\Exception $e) {
            $upload['error'] = 'FTP upload error: ' . $e->getMessage();
            $this->log_error("FTP exception: " . $e->getMessage());
        }

        return $upload;
    }

    public function ajax_test_ftp_connection(): void {
        check_ajax_referer('spoko_ftp_test', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized');
        }

        $host = sanitize_text_field($_POST['host'] ?? '');
        $user = sanitize_text_field($_POST['user'] ?? '');
        $pass = $_POST['pass'] ?? '';
        $port = absint($_POST['port'] ?? 21);
        $ssl = (bool) ($_POST['ssl'] ?? false);
        $passive = (bool) ($_POST['passive'] ?? true);
        $path = sanitize_text_field($_POST['path'] ?? '/');

        if (empty($host) || empty($user) || empty($pass)) {
            wp_send_json_error('Missing required fields');
        }

        $ftp = new FTP_Handler($host, $user, $pass, $port, $ssl, $passive);

        if (!$ftp->connect()) {
            wp_send_json_error('Connection failed: ' . $ftp->get_last_error());
        }

        // Test if path exists
        if (!$ftp->is_dir($path)) {
            wp_send_json_error("Connected, but path '{$path}' does not exist");
        }

        $ftp->disconnect();
        wp_send_json_success('Connection successful! Path exists and is accessible.');
    }

    public function modify_attachments_query($clauses, $query): array {
        global $wpdb;

        if ($this->is_media_library_query($query)) {
            $paged = (int) ($query->get('paged') ?: 1);
            $offset = ($paged - 1) * $this->settings['items_per_page'];
            
            $clauses['limits'] = $wpdb->prepare('LIMIT %d, %d', 
                $offset, 
                $this->settings['items_per_page']
            );
        }

        return $clauses;
    }

    public function pre_get_attachments($posts, $query): ?array {
        if ($this->is_media_library_query($query)) {
            $query->set('posts_per_page', $this->settings['items_per_page']);
        }
        return $posts;
    }

    public function modify_media_months($months): array {
        $cache_key = 'spoko_media_months_' . $this->settings['items_per_page'];
        $cached_months = wp_cache_get($cache_key);
        
        if ($cached_months !== false) {
            return $cached_months;
        }

        global $wpdb;
        $months = $wpdb->get_results($wpdb->prepare("
            SELECT DISTINCT YEAR(post_date) AS year, MONTH(post_date) AS month
            FROM $wpdb->posts
            WHERE post_type = 'attachment'
            ORDER BY post_date DESC
            LIMIT %d
        ", $this->settings['items_per_page']));

        wp_cache_set($cache_key, $months, '', HOUR_IN_SECONDS);
        return $months;
    }

    public function maybe_serve_webp(string $url, int $attachment_id): string {
        if (!$this->settings['enable_webp']) {
            return $url;
        }

        // Check if browser supports WebP
        if (!is_admin() && strpos($_SERVER['HTTP_ACCEPT'] ?? '', 'image/webp') !== false) {
            $webp_url = $url . '.webp';
            if ($this->remote_file_exists($webp_url)) {
                return $webp_url;
            }
        }

        // Check for AVIF support
        if ($this->settings['enable_avif'] && 
            !is_admin() && 
            strpos($_SERVER['HTTP_ACCEPT'] ?? '', 'image/avif') !== false) {
            $avif_url = $url . '.avif';
            if ($this->remote_file_exists($avif_url)) {
                return $avif_url;
            }
        }

        return $url;
    }

    public function pre_upload_optimization($file): array {
        try {
            if (!function_exists('imagecreatefromstring')) {
                return $file;
            }

            $mime_type = $file['type'];
            if (!in_array($mime_type, ['image/jpeg', 'image/png'])) {
                return $file;
            }

            $image = imagecreatefromstring(file_get_contents($file['tmp_name']));
            if ($image === false) {
                return $file;
            }

            // Basic optimization
            if ($mime_type === 'image/jpeg') {
                imagejpeg($image, $file['tmp_name'], 85);
            } elseif ($mime_type === 'image/png') {
                imagepng($image, $file['tmp_name'], 8);
            }

            imagedestroy($image);
        } catch (\Exception $e) {
            $this->log_error("Pre-upload optimization failed: " . $e->getMessage());
        }

        return $file;
    }

    public function generate_image_variants(int $attachment_id): void {
        try {
            $file = get_attached_file($attachment_id);
            if (!$file || !file_exists($file)) {
                return;
            }

            $mime_type = get_post_mime_type($attachment_id);
            if (!in_array($mime_type, ['image/jpeg', 'image/png'])) {
                return;
            }

            // Generate WebP
            if ($this->settings['enable_webp']) {
                $this->create_webp_variant($file);
            }

            // Generate AVIF
            if ($this->settings['enable_avif']) {
                $this->create_avif_variant($file);
            }
        } catch (\Exception $e) {
            $this->log_error("Variant generation failed for attachment {$attachment_id}: " . $e->getMessage());
        }
    }

    private function create_webp_variant(string $file): void {
        if (!function_exists('imagewebp')) {
            return;
        }

        $image = imagecreatefromstring(file_get_contents($file));
        if ($image === false) {
            return;
        }

        imagewebp($image, $file . '.webp', 85);
        imagedestroy($image);
    }

    private function create_avif_variant(string $file): void {
        if (!function_exists('imageavif')) {
            return;
        }

        $image = imagecreatefromstring(file_get_contents($file));
        if ($image === false) {
            return;
        }

        imageavif($image, $file . '.avif', 85);
        imagedestroy($image);
    }

    public function enqueue_scripts(): void {
        if (!$this->is_media_library_screen()) {
            return;
        }
    
        wp_enqueue_script(
            'spoko-external-media',
            plugins_url('js/lazy-load.js', __FILE__),
            [], // removed jQuery dependency
            '1.1',
            true
        );
    
        wp_add_inline_style('media', '
            .media-grid .thumbnail img.lazy-loading {
                opacity: 0;
                transition: opacity 0.3s ease-in-out;
                background: #f0f0f0;
            }
            .media-grid .thumbnail img.lazy-loading[src^="data:"] {
                opacity: 0.2;
            }
            .media-grid .thumbnail img.lazy-loading[src^="http"] {
                opacity: 1;
            }
        ');
    }

    public function add_settings_page(): void {
        add_options_page(
            'External Media Settings',
            'External Media',
            'manage_options',
            'external-media-settings',
            [$this, 'render_settings_page']
        );
    }

    public function register_settings(): void {
        register_setting(
            'spoko_external_media_options',
            self::OPTION_NAME,
            [
                'type' => 'array',
                'sanitize_callback' => [$this, 'sanitize_settings']
            ]
        );
    }

    public function render_settings_page(): void {
        if (!current_user_can('manage_options')) {
            return;
        }
        
        include plugin_dir_path(__FILE__) . 'templates/settings-page.php';
    }

    private function sanitize_settings(array $input): array {
        // Sanitize cdn_directory - remove leading/trailing slashes and sanitize
        $cdn_directory = sanitize_text_field($input['cdn_directory'] ?? '');
        $cdn_directory = trim($cdn_directory, '/');

        // Sanitize ftp_path - ensure it starts with /
        $ftp_path = sanitize_text_field($input['ftp_path'] ?? '/');
        $ftp_path = '/' . ltrim($ftp_path, '/');

        return [
            'upload_url' => untrailingslashit(esc_url_raw($input['upload_url'] ?? $this->settings['upload_url'])),
            'ftp_host' => sanitize_text_field($input['ftp_host'] ?? ''),
            'ftp_user' => sanitize_text_field($input['ftp_user'] ?? ''),
            'ftp_pass' => $input['ftp_pass'] ?? '',
            'ftp_port' => absint($input['ftp_port'] ?? 21) ?: 21,
            'ftp_path' => $ftp_path,
            'ftp_ssl' => (bool) ($input['ftp_ssl'] ?? false),
            'ftp_passive' => (bool) ($input['ftp_passive'] ?? true),
            'items_per_page' => absint($input['items_per_page'] ?? 10),
            'enable_webp' => (bool) ($input['enable_webp'] ?? true),
            'enable_avif' => (bool) ($input['enable_avif'] ?? true),
            'use_cdn' => (bool) ($input['use_cdn'] ?? false),
            'cdn_url' => untrailingslashit(esc_url_raw($input['cdn_url'] ?? '')),
            'cdn_directory' => $cdn_directory,
        ];
    }

    private function is_media_library_query($query): bool {
        return $query->is_admin && 
               $query->is_main_query() && 
               $query->get('post_type') === 'attachment';
    }

    private function is_media_library_screen(): bool {
        $screen = get_current_screen();
        return $screen && $screen->base === 'upload';
    }

    private function remote_file_exists(string $url): bool {
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_NOBODY, true);
        curl_exec($ch);
        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return $http_code === 200;
    }

    private function maybe_use_cdn(string $url): string {
        if ($this->settings['use_cdn'] && !empty($this->settings['cdn_url'])) {
            $cdn_base = $this->settings['cdn_url'];

            // Add directory prefix if configured
            if (!empty($this->settings['cdn_directory'])) {
                $cdn_base .= '/' . $this->settings['cdn_directory'];
            }

            return str_replace(
                $this->settings['upload_url'],
                $cdn_base,
                $url
            );
        }
        return $url;
    }

    private function log_error(string $message): void {
        if (WP_DEBUG) {
            error_log(
                sprintf('[SPOKO External Media] %s', $message), 
                3, 
                self::LOG_FILE
            );
        }
    }
}

class FTP_Handler {
    private string $host;
    private string $user;
    private string $pass;
    private int $port;
    private bool $ssl;
    private bool $passive;
    private mixed $connection = null;
    private string $last_error = '';

    public function __construct(
        string $host,
        string $user,
        string $pass,
        int $port = 21,
        bool $ssl = false,
        bool $passive = true
    ) {
        $this->host = $host;
        $this->user = $user;
        $this->pass = $pass;
        $this->port = $port;
        $this->ssl = $ssl;
        $this->passive = $passive;
    }

    public function connect(): bool {
        if ($this->connection) {
            return true;
        }

        try {
            if ($this->ssl) {
                $this->connection = @ftp_ssl_connect($this->host, $this->port, 30);
            } else {
                $this->connection = @ftp_connect($this->host, $this->port, 30);
            }

            if (!$this->connection) {
                $this->last_error = "Could not connect to FTP server: {$this->host}:{$this->port}";
                return false;
            }

            if (!@ftp_login($this->connection, $this->user, $this->pass)) {
                $this->last_error = "FTP login failed for user: {$this->user}";
                $this->disconnect();
                return false;
            }

            if ($this->passive) {
                ftp_pasv($this->connection, true);
            }

            return true;
        } catch (\Exception $e) {
            $this->last_error = $e->getMessage();
            return false;
        }
    }

    public function disconnect(): void {
        if ($this->connection) {
            @ftp_close($this->connection);
            $this->connection = null;
        }
    }

    public function upload(string $local_file, string $remote_file): bool {
        if (!$this->connect()) {
            return false;
        }

        // Normalize path separators
        $remote_file = str_replace('\\', '/', $remote_file);

        $mode = FTP_BINARY;
        $result = @ftp_put($this->connection, $remote_file, $local_file, $mode);

        if (!$result) {
            $this->last_error = "Failed to upload: {$local_file} -> {$remote_file}";
        }

        return $result;
    }

    public function mkdir_recursive(string $path): bool {
        if (!$this->connect()) {
            return false;
        }

        // Normalize path
        $path = str_replace('\\', '/', $path);
        $path = rtrim($path, '/');

        if ($this->is_dir($path)) {
            return true;
        }

        $parts = explode('/', $path);
        $current = '';

        foreach ($parts as $part) {
            if (empty($part)) {
                $current = '/';
                continue;
            }

            $current .= ($current === '/' ? '' : '/') . $part;

            if (!$this->is_dir($current)) {
                if (!@ftp_mkdir($this->connection, $current)) {
                    $this->last_error = "Failed to create directory: {$current}";
                    return false;
                }
            }
        }

        return true;
    }

    public function is_dir(string $path): bool {
        if (!$this->connect()) {
            return false;
        }

        $current = @ftp_pwd($this->connection);
        if (@ftp_chdir($this->connection, $path)) {
            @ftp_chdir($this->connection, $current);
            return true;
        }
        return false;
    }

    public function get_last_error(): string {
        return $this->last_error;
    }

    public function __destruct() {
        $this->disconnect();
    }
}

// Initialize the plugin
add_action('init', [External_Media_Directory::class, 'init']);