<?php
/**
 * Plugin Name: Twitter Archive Importer
 * Description: Import a Twitter/X archive (zip or tweets.js/json) as WordPress posts. Hashtags become tags, media is sideloaded, dates preserved, and imports run in batches.
 * Version: 1.0.0
 * Author: Cryptoball cryptoball7@gmail.com
 */

if (!defined('ABSPATH')) { exit; }

class TAI_Plugin {
    const MENU_SLUG = 'tai-importer';
    const OPTION_QUEUE = 'tai_import_queue';
    const OPTION_STATE = 'tai_import_state';
    const NONCE = 'tai_import_nonce';

    public function __construct() {
        add_action('admin_menu', [$this, 'menu']);
        add_action('admin_post_tai_start_import', [$this, 'handle_upload']);
        add_action('admin_post_tai_continue_import', [$this, 'handle_continue']);
        add_action('admin_notices', [$this, 'maybe_admin_notice']);
    }

    public function menu() {
        add_management_page(
            'Twitter Archive Importer',
            'Twitter Archive Importer',
            'manage_options',
            self::MENU_SLUG,
            [$this, 'render_page']
        );
    }

    private function get_default_state() {
        return [
            'offset' => 0,
            'total'  => 0,
            'created' => 0,
            'skipped' => 0,
            'batch_size' => 200,
            'post_status' => 'publish',
            'post_type' => 'post',
            'author' => get_current_user_id(),
            'in_progress' => false,
            'last_error' => '',
        ];
    }

    public function render_page() {
        if (!current_user_can('manage_options')) { return; }

        $state = get_option(self::OPTION_STATE, $this->get_default_state());
        $in_progress = !empty($state['in_progress']);
        ?>
        <div class="wrap">
            <h1>Twitter Archive Importer</h1>
            <p>Upload your Twitter/X archive (.zip) or the <code>tweets.js</code>/<code>.json</code> file. Imports run in batches to avoid timeouts. You can press <em>Continue Import</em> until done.</p>
            <hr>

            <h2>Start New Import</h2>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" enctype="multipart/form-data">
                <?php wp_nonce_field(self::NONCE, '_tai_nonce'); ?>
                <input type="hidden" name="action" value="tai_start_import">
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="tai_file">Archive file</label></th>
                        <td><input type="file" id="tai_file" name="tai_file" accept=".zip,.js,.json,.txt" required></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="post_status">Post status</label></th>
                        <td>
                            <select name="post_status" id="post_status">
                                <option value="publish">Publish</option>
                                <option value="draft">Draft</option>
                                <option value="private">Private</option>
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="post_type">Post type</label></th>
                        <td>
                            <select name="post_type" id="post_type">
                                <option value="post">Post</option>
                                <option value="tai_tweet">Custom “Tweet” type</option>
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="batch_size">Batch size</label></th>
                        <td><input type="number" min="10" max="500" step="10" name="batch_size" id="batch_size" value="200"></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="author">Author</label></th>
                        <td>
                            <?php
                            wp_dropdown_users([
                                'name' => 'author',
                                'selected' => get_current_user_id(),
                                'who' => 'authors',
                                'show' => 'display_name_with_login',
                            ]);
                            ?>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="download_media">Download media</label></th>
                        <td>
                            <label><input type="checkbox" name="download_media" id="download_media" value="1" checked> Try to sideload images/videos into the Media Library</label>
                        </td>
                    </tr>
                </table>
                <?php submit_button('Start Import', 'primary'); ?>
            </form>

            <?php if ($in_progress): ?>
                <hr>
                <h2>Continue Import</h2>
                <p><strong><?php echo intval($state['offset']); ?></strong> / <strong><?php echo intval($state['total']); ?></strong> tweets processed. Created: <?php echo intval($state['created']); ?>. Skipped: <?php echo intval($state['skipped']); ?>.</p>
                <?php if (!empty($state['last_error'])): ?>
                    <div class="notice notice-error"><p><?php echo esc_html($state['last_error']); ?></p></div>
                <?php endif; ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <?php wp_nonce_field(self::NONCE, '_tai_nonce'); ?>
                    <input type="hidden" name="action" value="tai_continue_import">
                    <?php submit_button('Continue Import', 'secondary'); ?>
                </form>
            <?php endif; ?>

            <hr>
            <details>
                <summary><strong>Notes about archives and media</strong></summary>
                <ul style="list-style:disc;margin-left:1.25rem">
                    <li>Your archive may contain <code>data/tweets.js</code> (with a “<code>window.YTD...</code>” prefix) or one or more <code>*.json</code> files. This importer detects both.</li>
                    <li>Media files aren’t always bundled in the archive; when missing, the importer attempts to download from the media URLs found in the tweet JSON.</li>
                    <li>Very large archives can take multiple “Continue” clicks depending on your server limits.</li>
                </ul>
            </details>
        </div>
        <?php
    }

    public function handle_upload() {
        if (!current_user_can('manage_options')) { wp_die('Forbidden'); }
        check_admin_referer(self::NONCE, '_tai_nonce');

        // Optional: register a custom post type if chosen
        if (!empty($_POST['post_type']) && $_POST['post_type'] === 'tai_tweet') {
            $this->register_cpt();
        }

        // Upload handling
        if (empty($_FILES['tai_file']['name'])) {
            $this->set_error_and_redirect('Please choose a file.');
        }

        require_once ABSPATH . 'wp-admin/includes/file.php';
        $overrides = ['test_form' => false, 'mimes' => [
            'zip'  => 'application/zip',
            'js'   => 'application/javascript',
            'json' => 'application/json',
            'txt'  => 'text/plain',
        ]];
        $file = wp_handle_upload($_FILES['tai_file'], $overrides);

        if (isset($file['error'])) {
            $this->set_error_and_redirect('Upload error: ' . $file['error']);
        }

        // Extract/parse tweets
        $tweets = [];
        $tmp_dir = null;

        try {
            $path = $file['file'];
            $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));

            if ($ext === 'zip') {
                if (!class_exists('ZipArchive')) {
                    throw new Exception('ZipArchive is not available on this server.');
                }
                $zip = new ZipArchive();
                if ($zip->open($path) !== true) {
                    throw new Exception('Failed to open zip.');
                }
                $tmp_dir = wp_upload_dir()['basedir'] . '/tai_tmp_' . wp_generate_password(8, false, false);
                if (!wp_mkdir_p($tmp_dir)) { throw new Exception('Failed to create temp directory.'); }
                $zip->extractTo($tmp_dir);
                $zip->close();

                $tweets_files = $this->find_tweets_files($tmp_dir);
                if (empty($tweets_files)) {
                    throw new Exception('Could not locate tweets.js/json inside the zip.');
                }

                foreach ($tweets_files as $f) {
                    $tweets = array_merge($tweets, $this->parse_tweets_file($f));
                }
            } else {
                $tweets = $this->parse_tweets_file($path);
            }

            if (empty($tweets)) {
                throw new Exception('No tweets found to import.');
            }

            // Normalize and sort by created_at ascending (oldest first).
            $tweets = array_values(array_filter(array_map([$this, 'normalize_tweet'], $tweets)));
            usort($tweets, function($a,$b){
                return strtotime($a['created_at']) <=> strtotime($b['created_at']);
            });

            // Stash queue + state
            update_option(self::OPTION_QUEUE, $tweets, false);

            $state = $this->get_default_state();
            $state['total'] = count($tweets);
            $state['in_progress'] = true;
            $state['post_status'] = in_array($_POST['post_status'] ?? 'publish', ['publish','draft','private'], true) ? $_POST['post_status'] : 'publish';
            $state['post_type'] = ($_POST['post_type'] ?? 'post') === 'tai_tweet' ? 'tai_tweet' : 'post';
            $state['author'] = intval($_POST['author'] ?? get_current_user_id());
            $state['batch_size'] = max(10, min(500, intval($_POST['batch_size'] ?? 200)));
            $state['download_media'] = !empty($_POST['download_media']);
            update_option(self::OPTION_STATE, $state, false);

            // Kick off first batch immediately
            $this->process_batch();

        } catch (Exception $e) {
            $this->set_error_and_redirect($e->getMessage());
        } finally {
            if ($tmp_dir && is_dir($tmp_dir)) {
                $this->rrmdir($tmp_dir);
            }
            // Remove uploaded temp file
            if (!empty($file['file']) && file_exists($file['file'])) {
                @unlink($file['file']);
            }
        }

        wp_safe_redirect(admin_url('tools.php?page=' . self::MENU_SLUG));
        exit;
    }

    public function handle_continue() {
        if (!current_user_can('manage_options')) { wp_die('Forbidden'); }
        check_admin_referer(self::NONCE, '_tai_nonce');
        $this->process_batch();
        wp_safe_redirect(admin_url('tools.php?page=' . self::MENU_SLUG));
        exit;
    }

    private function process_batch() {
        $state = get_option(self::OPTION_STATE, $this->get_default_state());
        $queue = get_option(self::OPTION_QUEUE, []);

        if (empty($state['in_progress'])) {
            return;
        }

        $start = intval($state['offset']);
        $end = min($start + intval($state['batch_size']), intval($state['total']));

        if ($start >= $end) {
            // Done
            $state['in_progress'] = false;
            update_option(self::OPTION_STATE, $state, false);
            delete_option(self::OPTION_QUEUE);
            add_action('admin_notices', function() use ($state) {
                echo '<div class="notice notice-success is-dismissible"><p>Twitter import complete. Created: ' . intval($state['created']) . ', Skipped: ' . intval($state['skipped']) . '.</p></div>';
            });
            return;
        }

        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';

        for ($i = $start; $i < $end; $i++) {
            $tw = $queue[$i] ?? null;
            if (!$tw) { $state['skipped']++; continue; }

            // Avoid duplicates: check by original tweet id stored as meta
            $existing = $this->find_existing_by_tweet_id($tw['id']);
            if ($existing) { $state['skipped']++; continue; }

            $content = $this->render_content($tw);
            $title = $this->make_title($tw);

            $postarr = [
                'post_type'    => $state['post_type'],
                'post_status'  => $state['post_status'],
                'post_title'   => $title,
                'post_content' => $content,
                'post_author'  => $state['author'],
                'post_date_gmt'=> gmdate('Y-m-d H:i:s', strtotime($tw['created_at'])),
                'post_date'    => get_date_from_gmt(gmdate('Y-m-d H:i:s', strtotime($tw['created_at'])))
            ];

            $post_id = wp_insert_post($postarr, true);
            if (is_wp_error($post_id)) {
                $state['skipped']++;
                $state['last_error'] = $post_id->get_error_message();
                continue;
            }

            // Tags from hashtags
            if (!empty($tw['hashtags'])) {
                wp_set_post_terms($post_id, $tw['hashtags'], 'post_tag', true);
            }

            // Meta
            update_post_meta($post_id, '_tai_tweet_id', sanitize_text_field($tw['id']));
            update_post_meta($post_id, '_tai_tweet_raw', wp_json_encode($tw));

            // Sideload media
            if (!empty($state['download_media']) && !empty($tw['media'])) {
                foreach ($tw['media'] as $murl) {
                    $att_id = $this->sideload_media($murl, $post_id);
                    if ($att_id && !get_post_thumbnail_id($post_id)) {
                        set_post_thumbnail($post_id, $att_id);
                    }
                }
            }

            $state['created']++;
        }

        $state['offset'] = $end;
        update_option(self::OPTION_STATE, $state, false);
    }

    private function find_tweets_files($dir) {
        $results = [];
        $rii = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir));
        foreach ($rii as $file) {
            if ($file->isDir()) continue;
            $name = strtolower($file->getFilename());
            if ($name === 'tweets.js' || substr($name, -5) === '.json' || substr($name, -7) === '.js') {
                $results[] = $file->getPathname();
            }
        }
        return $results;
    }

    private function parse_tweets_file($path) {
        $raw = file_get_contents($path);
        if ($raw === false) { throw new Exception('Failed to read ' . basename($path)); }

        // Strip possible JS prefix like: window.YTD.tweets.part0 = [ ... ];
        $start = strpos($raw, '[');
        if ($start !== false) {
            $candidate = trim(substr($raw, $start));
            // also strip trailing semicolon if present
            $candidate = rtrim($candidate, ";\n\r\t ");
        } else {
            $candidate = $raw;
        }

        $data = json_decode($candidate, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($data)) {
            // Some archives store as array of objects with key "tweet"
            // Try a second-chance decode: find first { if array not detected.
            $data = json_decode($raw, true);
            if (json_last_error() !== JSON_ERROR_NONE || !is_array($data)) {
                throw new Exception('Invalid JSON in ' . basename($path));
            }
        }

        // Normalize to list of tweet arrays
        $tweets = [];
        foreach ($data as $item) {
            if (isset($item['tweet'])) {
                $tweets[] = $item['tweet'];
            } else {
                $tweets[] = $item;
            }
        }
        return $tweets;
    }

    private function normalize_tweet($t) {
        // Expect keys like id, id_str, created_at, full_text/text, entities, favorite_count, retweet_count, etc.
        if (empty($t)) return null;

        $id = $t['id_str'] ?? $t['id'] ?? null;
        $created = $t['created_at'] ?? null;
        $text = $t['full_text'] ?? $t['text'] ?? '';
        if (!$id || !$created) return null;

        $entities = $t['entities'] ?? [];
        $hashtags = array_map(function($h){ return (is_array($h) && !empty($h['text'])) ? sanitize_text_field($h['text']) : ''; }, $entities['hashtags'] ?? []);
        $hashtags = array_values(array_filter($hashtags));

        // Collect media URLs if present
        $media_urls = [];
        if (!empty($entities['media'])) {
            foreach ($entities['media'] as $m) {
                if (!empty($m['media_url_https'])) {
                    $media_urls[] = $m['media_url_https'];
                } elseif (!empty($m['media_url'])) {
                    $media_urls[] = $m['media_url'];
                }
            }
        }
        // extended_entities for higher-res / multiple items
        if (!empty($t['extended_entities']['media'])) {
            foreach ($t['extended_entities']['media'] as $m) {
                if (!empty($m['media_url_https'])) {
                    $media_urls[] = $m['media_url_https'];
                } elseif (!empty($m['media_url'])) {
                    $media_urls[] = $m['media_url'];
                }
                // for videos, try to grab best variant
                if (!empty($m['video_info']['variants'])) {
                    $best = null;
                    foreach ($m['video_info']['variants'] as $v) {
                        if (!empty($v['url']) && (!isset($v['content_type']) || stripos($v['content_type'], 'mp4') !== false)) {
                            if (!$best || (intval($v['bitrate'] ?? 0) > intval($best['bitrate'] ?? 0))) {
                                $best = $v;
                            }
                        }
                    }
                    if ($best && !empty($best['url'])) {
                        $media_urls[] = $best['url'];
                    }
                }
            }
        }
        $media_urls = array_values(array_unique($media_urls));

        // URLs, mentions, hashtags for linkifying
        $urls = $entities['urls'] ?? [];
        $mentions = $entities['user_mentions'] ?? [];

        return [
            'id' => (string)$id,
            'created_at' => $created,
            'text' => (string)$text,
            'hashtags' => $hashtags,
            'urls' => $urls,
            'mentions' => $mentions,
            'media' => $media_urls
        ];
    }

    private function render_content($tw) {
        $text = $tw['text'];

        // Expand URLs
        if (!empty($tw['urls'])) {
            foreach ($tw['urls'] as $u) {
                $disp = $u['display_url'] ?? $u['expanded_url'] ?? $u['url'] ?? '';
                $href = $u['expanded_url'] ?? $u['url'] ?? '';
                if ($href) {
                    $text = str_replace($u['url'], '<a href="'.esc_url($href).'" target="_blank" rel="noopener">'.esc_html($disp).'</a>', $text);
                }
            }
        }

        // Linkify mentions and hashtags (best-effort)
        $text = preg_replace_callback('/(^|\\s)@([A-Za-z0-9_]{1,15})\\b/', function($m){
            $user = $m[2];
            $link = 'https://twitter.com/' . $user;
            return $m[1] . '<a href="'.esc_url($link).'" target="_blank" rel="noopener">@' . esc_html($user) . '</a>';
        }, $text);

        $text = preg_replace_callback('/(^|\\s)#(\\p{L}[\\p{L}0-9_]{0,139})/u', function($m){
            $tag = $m[2];
            $link = 'https://twitter.com/hashtag/' . rawurlencode($tag);
            return $m[1] . '<a href="'.esc_url($link).'" target="_blank" rel="noopener">#' . esc_html($tag) . '</a>';
        }, $text);

        // Wrap as paragraph(s)
        $content = wpautop($text);

        // If media present but we aren't sideloading (or in addition), show remote media as fallback
        if (!empty($tw['media'])) {
            foreach ($tw['media'] as $murl) {
                $safe = esc_url($murl);
                if (preg_match('/\\.(mp4|mov)(\\?.*)?$/i', $murl)) {
                    $content .= "\n\n" . sprintf('<video controls preload="metadata" src="%s" style="max-width:100%%;height:auto"></video>', $safe);
                } else {
                    $content .= "\n\n" . sprintf('<img src="%s" alt="" style="max-width:100%%;height:auto" />', $safe);
                }
            }
        }

        // Tiny meta footer with original timestamp + link (if reconstructable)
        $ts = esc_html(gmdate('Y-m-d H:i', strtotime($tw['created_at']))) . ' UTC';
        $tweet_link = !empty($tw['id']) ? 'https://twitter.com/i/web/status/' . rawurlencode($tw['id']) : '';
        if ($tweet_link) {
            $content .= sprintf('<p><em>Imported from Twitter • <a href="%s" target="_blank" rel="noopener">View original</a> • %s</em></p>', esc_url($tweet_link), $ts);
        } else {
            $content .= sprintf('<p><em>Imported from Twitter • %s</em></p>', $ts);
        }

        return $content;
    }

    private function make_title($tw) {
        $plain = wp_strip_all_tags($tw['text']);
        $plain = preg_replace('/\\s+/', ' ', $plain);
        $plain = trim($plain);

        if ($plain === '') {
            return 'Tweet on ' . date_i18n(get_option('date_format') . ' ' . get_option('time_format'), strtotime($tw['created_at']));
        }
        // Use a short excerpt as title
        $max = 80;
        if (mb_strlen($plain) > $max) {
            $plain = mb_substr($plain, 0, $max - 1) . '…';
        }
        return $plain;
    }

    private function sideload_media($url, $post_id) {
        // Some twitter CDNs require stripping query params
        $clean = preg_replace('/\\?.*$/', '', $url);
        $tmp = download_url($clean);
        if (is_wp_error($tmp)) {
            // Try original with params as fallback
            $tmp = download_url($url);
            if (is_wp_error($tmp)) return 0;
        }

        $filename = basename(parse_url($clean, PHP_URL_PATH));
        $file = [
            'name' => sanitize_file_name($filename),
            'type' => mime_content_type($tmp) ?: 'image/jpeg',
            'tmp_name' => $tmp,
            'size' => filesize($tmp),
        ];

        $overrides = ['test_form' => false];
        $results = wp_handle_sideload($file, $overrides);

        if (!empty($results['error'])) {
            @unlink($tmp);
            return 0;
        }

        $attachment = [
            'post_mime_type' => $results['type'],
            'post_title'     => preg_replace('/\\.[^.]+$/', '', $filename),
            'post_content'   => '',
            'post_status'    => 'inherit'
        ];

        $attach_id = wp_insert_attachment($attachment, $results['file'], $post_id);
        if (is_wp_error($attach_id)) return 0;

        $attach_data = wp_generate_attachment_metadata($attach_id, $results['file']);
        wp_update_attachment_metadata($attach_id, $attach_data);

        // Append into post content
        $html = '';
        if (preg_match('/^video\\//', $results['type'])) {
            $html = wp_video_shortcode(['src' => $results['url']]);
        } else {
            $html = wp_get_attachment_image($attach_id, 'large');
        }
        if ($html) {
            $post = get_post($post_id);
            $post->post_content .= "\n\n" . $html;
            wp_update_post($post);
        }

        return $attach_id;
    }

    private function find_existing_by_tweet_id($tweet_id) {
        $q = new WP_Query([
            'post_type' => ['post', 'tai_tweet'],
            'posts_per_page' => 1,
            'meta_key' => '_tai_tweet_id',
            'meta_value' => (string)$tweet_id,
            'fields' => 'ids',
            'no_found_rows' => true,
        ]);
        return $q->have_posts() ? $q->posts[0] : 0;
    }

    private function rrmdir($dir) {
        if (!is_dir($dir)) return;
        $objects = scandir($dir);
        foreach ($objects as $object) {
            if ($object == "." || $object == "..") continue;
            $path = $dir . "/" . $object;
            if (is_dir($path)) $this->rrmdir($path);
            else @unlink($path);
        }
        @rmdir($dir);
    }

    private function set_error_and_redirect($msg) {
        $state = get_option(self::OPTION_STATE, $this->get_default_state());
        $state['last_error'] = $msg;
        update_option(self::OPTION_STATE, $state, false);
        wp_safe_redirect(admin_url('tools.php?page=' . self::MENU_SLUG));
        exit;
    }

    public function maybe_admin_notice() {
        if (!current_user_can('manage_options')) return;
        $state = get_option(self::OPTION_STATE, $this->get_default_state());
        if (!empty($state['last_error'])) {
            echo '<div class="notice notice-error is-dismissible"><p>' . esc_html($state['last_error']) . '</p></div>';
            // Clear after showing once
            $state['last_error'] = '';
            update_option(self::OPTION_STATE, $state, false);
        }
    }

    private function register_cpt() {
        if (post_type_exists('tai_tweet')) return;
        register_post_type('tai_tweet', [
            'label' => 'Tweets',
            'public' => true,
            'show_in_menu' => true,
            'supports' => ['title','editor','thumbnail','author','custom-fields','revisions'],
            'has_archive' => true,
            'rewrite' => ['slug' => 'tweets'],
        ]);
    }
}

add_action('init', function() {
    // Register CPT early so templates work if chosen
    if (isset($_POST['post_type']) && $_POST['post_type'] === 'tai_tweet') {
        (new TAI_Plugin())->register_cpt();
    }
});

new TAI_Plugin();
