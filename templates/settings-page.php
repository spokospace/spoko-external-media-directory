<?php
/**
 * Settings page template for SPOKO External Media Directory
 */

if (!defined('ABSPATH')) {
    exit;
}

$settings = get_option('spoko_external_media_settings', []);
?>
<div class="wrap">
    <h1><?php echo esc_html(get_admin_page_title()); ?></h1>

    <form method="post" action="options.php">
        <?php settings_fields('spoko_external_media_options'); ?>

        <h2 class="title">FTP Configuration</h2>
        <table class="form-table" role="presentation">
            <tr>
                <th scope="row">
                    <label for="ftp_host">FTP Host</label>
                </th>
                <td>
                    <input type="text"
                           id="ftp_host"
                           name="spoko_external_media_settings[ftp_host]"
                           value="<?php echo esc_attr($settings['ftp_host'] ?? ''); ?>"
                           class="regular-text"
                           placeholder="ftp.example.com">
                    <p class="description">FTP server hostname (without ftp:// prefix)</p>
                </td>
            </tr>

            <tr>
                <th scope="row">
                    <label for="ftp_user">FTP Username</label>
                </th>
                <td>
                    <input type="text"
                           id="ftp_user"
                           name="spoko_external_media_settings[ftp_user]"
                           value="<?php echo esc_attr($settings['ftp_user'] ?? ''); ?>"
                           class="regular-text"
                           autocomplete="off">
                </td>
            </tr>

            <tr>
                <th scope="row">
                    <label for="ftp_pass">FTP Password</label>
                </th>
                <td>
                    <input type="password"
                           id="ftp_pass"
                           name="spoko_external_media_settings[ftp_pass]"
                           value="<?php echo esc_attr($settings['ftp_pass'] ?? ''); ?>"
                           class="regular-text"
                           autocomplete="new-password">
                </td>
            </tr>

            <tr>
                <th scope="row">
                    <label for="ftp_port">FTP Port</label>
                </th>
                <td>
                    <input type="number"
                           id="ftp_port"
                           name="spoko_external_media_settings[ftp_port]"
                           value="<?php echo esc_attr($settings['ftp_port'] ?? 21); ?>"
                           class="small-text"
                           min="1"
                           max="65535">
                    <p class="description">Default: 21</p>
                </td>
            </tr>

            <tr>
                <th scope="row">
                    <label for="ftp_path">Remote Path</label>
                </th>
                <td>
                    <input type="text"
                           id="ftp_path"
                           name="spoko_external_media_settings[ftp_path]"
                           value="<?php echo esc_attr($settings['ftp_path'] ?? '/'); ?>"
                           class="regular-text"
                           placeholder="/public_html">
                    <p class="description">Remote directory path where files will be uploaded</p>
                </td>
            </tr>

            <tr>
                <th scope="row">FTP Options</th>
                <td>
                    <fieldset>
                        <label for="ftp_ssl">
                            <input type="checkbox"
                                   id="ftp_ssl"
                                   name="spoko_external_media_settings[ftp_ssl]"
                                   value="1"
                                   <?php checked($settings['ftp_ssl'] ?? false); ?>>
                            Use SSL/TLS (FTPS)
                        </label>
                        <br>
                        <label for="ftp_passive">
                            <input type="checkbox"
                                   id="ftp_passive"
                                   name="spoko_external_media_settings[ftp_passive]"
                                   value="1"
                                   <?php checked($settings['ftp_passive'] ?? true); ?>>
                            Use passive mode (recommended)
                        </label>
                    </fieldset>
                </td>
            </tr>

            <tr>
                <th scope="row">Test Connection</th>
                <td>
                    <button type="button" id="test-ftp-connection" class="button button-secondary">
                        Test FTP Connection
                    </button>
                    <span id="ftp-test-result" style="margin-left: 10px;"></span>
                </td>
            </tr>
        </table>

        <h2 class="title">Media URL Configuration</h2>
        <table class="form-table" role="presentation">
            <tr>
                <th scope="row">
                    <label for="media_url">Media URL</label>
                </th>
                <td>
                    <input type="url"
                           id="media_url"
                           name="spoko_external_media_settings[media_url]"
                           value="<?php echo esc_attr($settings['media_url'] ?? ''); ?>"
                           class="regular-text"
                           placeholder="https://cdn.example.com">
                    <p class="description">Public URL where uploaded media will be accessible</p>
                </td>
            </tr>

            <tr>
                <th scope="row">
                    <label for="media_directory">URL Directory</label>
                </th>
                <td>
                    <input type="text"
                           id="media_directory"
                           name="spoko_external_media_settings[media_directory]"
                           value="<?php echo esc_attr($settings['media_directory'] ?? ''); ?>"
                           class="regular-text"
                           placeholder="blog">
                    <p class="description">
                        Optional directory prefix in URL (e.g., <code>blog</code> results in <code>cdn.example.com/blog/...</code>)
                    </p>
                </td>
            </tr>
        </table>

        <?php
        $preview_base = $settings['media_url'] ?? 'https://cdn.example.com';
        if (empty($preview_base)) {
            $preview_base = 'https://cdn.example.com';
        }
        if (!empty($settings['media_directory'])) {
            $preview_base .= '/' . trim($settings['media_directory'], '/');
        }
        ?>
        <div class="notice notice-info inline" style="margin: 20px 0;">
            <p><strong>URL Preview:</strong> <code><?php echo esc_html($preview_base); ?>/2024/01/example-image.jpg</code></p>
        </div>

        <h2 class="title">Media Library</h2>
        <table class="form-table" role="presentation">
            <tr>
                <th scope="row">
                    <label for="items_per_page">Items per Page</label>
                </th>
                <td>
                    <input type="number"
                           id="items_per_page"
                           name="spoko_external_media_settings[items_per_page]"
                           value="<?php echo esc_attr($settings['items_per_page'] ?? 20); ?>"
                           min="1"
                           max="100"
                           class="small-text">
                    <p class="description">Number of media items to display per page in Media Library</p>
                </td>
            </tr>
        </table>

        <h2 class="title">Image Optimization</h2>
        <table class="form-table" role="presentation">
            <tr>
                <th scope="row">Format Conversion</th>
                <td>
                    <fieldset>
                        <label for="enable_webp">
                            <input type="checkbox"
                                   id="enable_webp"
                                   name="spoko_external_media_settings[enable_webp]"
                                   value="1"
                                   <?php checked($settings['enable_webp'] ?? true); ?>>
                            Enable WebP conversion
                        </label>
                        <br>
                        <label for="enable_avif">
                            <input type="checkbox"
                                   id="enable_avif"
                                   name="spoko_external_media_settings[enable_avif]"
                                   value="1"
                                   <?php checked($settings['enable_avif'] ?? true); ?>>
                            Enable AVIF conversion
                        </label>
                    </fieldset>
                    <p class="description">Automatically create WebP/AVIF variants of uploaded images</p>
                </td>
            </tr>
        </table>

        <?php submit_button('Save Settings'); ?>
    </form>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const testBtn = document.getElementById('test-ftp-connection');
    const resultSpan = document.getElementById('ftp-test-result');

    testBtn.addEventListener('click', function() {
        testBtn.disabled = true;
        resultSpan.innerHTML = '<span style="color: #666;">Testing...</span>';

        const data = new FormData();
        data.append('action', 'spoko_test_ftp');
        data.append('nonce', '<?php echo wp_create_nonce('spoko_ftp_test'); ?>');
        data.append('host', document.getElementById('ftp_host').value);
        data.append('user', document.getElementById('ftp_user').value);
        data.append('pass', document.getElementById('ftp_pass').value);
        data.append('port', document.getElementById('ftp_port').value);
        data.append('ssl', document.getElementById('ftp_ssl').checked ? '1' : '0');
        data.append('passive', document.getElementById('ftp_passive').checked ? '1' : '0');
        data.append('path', document.getElementById('ftp_path').value);

        fetch(ajaxurl, {
            method: 'POST',
            body: data
        })
        .then(response => response.json())
        .then(result => {
            if (result.success) {
                resultSpan.innerHTML = '<span style="color: green;">' + result.data + '</span>';
            } else {
                resultSpan.innerHTML = '<span style="color: red;">' + result.data + '</span>';
            }
        })
        .catch(error => {
            resultSpan.innerHTML = '<span style="color: red;">Request failed: ' + error + '</span>';
        })
        .finally(() => {
            testBtn.disabled = false;
        });
    });
});
</script>

<style>
h2.title {
    padding-top: 20px;
    border-top: 1px solid #c3c4c7;
    margin-top: 30px;
}
h2.title:first-of-type {
    border-top: none;
    margin-top: 0;
    padding-top: 0;
}
</style>
