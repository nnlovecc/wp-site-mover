<?php
/**
 * Plugin Name:       WP 搬站助手
 * Plugin URI:        https://993629.xyz/
 * Description:       从另一个 WordPress 站点搬运文章、页面、分类、标签与媒体库，并把文章中的图片、视频下载到本地并替换为本地链接。支持分批搬运、断点续搬、文章内链替换；文章作者按源站同步，源站没有同名用户时自动新建。
 * Version:           1.1.0
 * Requires at least: 5.6
 * Requires PHP:      7.4
 * Author:            张爱洪
 * Text Domain:       wp-site-mover
 */

if (!defined('ABSPATH')) {
    exit;
}

define('WSM_VERSION', '1.1.0');
define('WSM_OPT_MEDIA_MAP', 'wsm_media_map');   // 旧媒体 URL => ['url' => 新 URL, 'id' => 附件 ID]
define('WSM_OPT_POST_MAP', 'wsm_post_map');     // 旧文章 ID => 新文章 ID
define('WSM_OPT_LINK_MAP', 'wsm_link_map');     // 旧文章链接 => 新文章链接
define('WSM_OPT_TERM_MAP', 'wsm_term_map');     // cat_旧ID / tag_旧ID => 新 term_id
define('WSM_OPT_LOG', 'wsm_log');               // 搬运日志（最近 200 行）
define('WSM_OPT_AUTHOR_MAP', 'wsm_author_map'); // 源站作者 ID => 本站用户 ID

define('WSM_MEDIA_EXTS', 'jpg,jpeg,png,gif,webp,svg,bmp,ico,avif,mp4,m4v,webm,mov,avi,mkv,mp3,wav,ogg,oga,pdf');

/* ============================================================
 * 后台菜单与管理页面
 * ============================================================ */

add_action('admin_menu', 'wsm_admin_menu');
function wsm_admin_menu() {
    add_management_page(
        'WP 搬站助手',
        '搬站助手',
        'manage_options',
        'wp-site-mover',
        'wsm_admin_page'
    );
}

function wsm_admin_page() {
    if (!current_user_can('manage_options')) {
        wp_die('没有权限。');
    }
    $nonce = wp_create_nonce('wsm_nonce');
    ?>
    <div class="wrap">
        <h1>WP 搬站助手 <span style="font-size:13px;color:#666;">v<?php echo esc_html(WSM_VERSION); ?></span></h1>
        <p>从另一个 WordPress 站点搬运全部内容到本站：文章、页面、分类、标签、媒体库，并把文章里的图片、视频下载到本站媒体库，链接全部换成本地链接。文章作者按源站同步，源站没有同名用户时自动新建同名作者账号。</p>

        <div class="notice notice-info inline" style="margin:10px 0;">
            <p><strong>使用前请确认：</strong></p>
            <ol style="margin:5px 0 5px 18px;">
                <li>源站点的 REST API 可以访问（WordPress 默认开启），即能打开 <code>源站地址/wp-json/</code>；</li>
                <li>源站点如果是公开站，不用填账号密码；如果源站设置了登录可见或想搬运草稿、私密文章，请填写源站管理员的用户名和<strong>应用密码</strong>（源站后台 → 用户 → 个人资料 → 应用密码）；</li>
                <li>搬运按批次进行，每批默认 5 篇文章，大视频可能因服务器超时下载失败，失败的文件会保留原链接并记入日志，可稍后单独重试；</li>
                <li>已搬运过的文章会自动跳过（按旧 ID 识别），中途中断后点“开始搬运”可以断点续搬。</li>
                <li>已搬过的文章如果作者不对，填好源站地址后点“修复文章作者”可以按源站重新同步作者，不会重复导入文章。</li>
            </ol>
        </div>

        <table class="form-table" style="max-width:760px;">
            <tr>
                <th scope="row"><label for="wsm_source">源站点地址 *</label></th>
                <td><input type="url" id="wsm_source" class="regular-text" placeholder="https://example.com" style="width:100%;" />
                    <p class="description">填另一个 WordPress 站的首页地址，不要带 /wp-json/，末尾斜杠有没有都可以。</p></td>
            </tr>
            <tr>
                <th scope="row"><label for="wsm_user">源站用户名（可选）</label></th>
                <td><input type="text" id="wsm_user" class="regular-text" autocomplete="off" /></td>
            </tr>
            <tr>
                <th scope="row"><label for="wsm_pass">源站应用密码（可选）</label></th>
                <td><input type="password" id="wsm_pass" class="regular-text" autocomplete="new-password" />
                    <p class="description">不是登录密码，是源站后台生成的应用密码（形如 abcd efgh ijkl mnop，空格不用管）。</p></td>
            </tr>
            <tr>
                <th scope="row"><label for="wsm_batch">每批文章数</label></th>
                <td><input type="number" id="wsm_batch" value="5" min="1" max="20" style="width:70px;" />
                    <span class="description">免费主机建议 3–5，服务器超时就调小。</span></td>
            </tr>
            <tr>
                <th scope="row">搬运内容</th>
                <td>
                    <label><input type="checkbox" id="wsm_do_terms" checked /> 分类和标签</label><br/>
                    <label><input type="checkbox" id="wsm_do_posts" checked /> 文章</label><br/>
                    <label><input type="checkbox" id="wsm_do_pages" checked /> 页面</label><br/>
                    <label><input type="checkbox" id="wsm_do_cpts" /> 自定义文章类型（通过 REST 公开的类型）</label><br/>
                    <label><input type="checkbox" id="wsm_do_media_lib" checked /> 源站媒体库（不在文章里出现过的图片、视频也搬过来）</label><br/>
                    <label><input type="checkbox" id="wsm_do_localize" checked /> 下载文章中的图片、视频到本地并替换链接</label><br/>
                    <label><input type="checkbox" id="wsm_do_links" checked /> 替换文章内链（旧文章链接 → 本站新链接）</label>
                </td>
            </tr>
        </table>

        <p>
            <button type="button" id="wsm_btn_test" class="button">检测连接</button>
            <button type="button" id="wsm_btn_start" class="button button-primary">开始搬运</button>
            <button type="button" id="wsm_btn_stop" class="button" disabled>停止</button>
            <button type="button" id="wsm_btn_reset" class="button">清空搬运记录</button>
            <button type="button" id="wsm_btn_fix_authors" class="button">修复文章作者</button>
            <span id="wsm_test_result" style="margin-left:10px;"></span>
        </p>

        <h2>进度</h2>
        <div style="background:#fff;border:1px solid #ccd0d4;padding:12px;max-width:760px;">
            <div style="background:#eee;height:18px;border-radius:3px;overflow:hidden;">
                <div id="wsm_bar" style="background:#2271b1;height:18px;width:0%;"></div>
            </div>
            <p id="wsm_status" style="margin:8px 0 0;">就绪。</p>
        </div>

        <h2>日志</h2>
        <div id="wsm_log" style="background:#1d2327;color:#eee;font-family:Consolas,Monaco,monospace;font-size:12px;line-height:1.7;padding:12px;max-width:760px;height:300px;overflow-y:auto;white-space:pre-wrap;">等待开始…</div>
    </div>

    <script type="text/javascript">
    jQuery(function($){
        var WSM = {
            running: false,
            stop: false,
            nonce: '<?php echo esc_js($nonce); ?>',
            source: '', user: '', pass: '', batch: 5,
            done: 0, total: 0
        };

        function log(msg, cls){
            var $log = $('#wsm_log');
            if ($log.text() === '等待开始…') $log.text('');
            var time = new Date().toLocaleTimeString();
            var color = cls === 'err' ? '#f88' : (cls === 'ok' ? '#8f8' : '#eee');
            $log.append($('<div>').css('color', color).text('[' + time + '] ' + msg));
            $log.scrollTop($log[0].scrollHeight);
        }

        function setProgress(done, total, text){
            WSM.done = done; WSM.total = total;
            var pct = total > 0 ? Math.round(done / total * 100) : 0;
            $('#wsm_bar').css('width', pct + '%');
            $('#wsm_status').text(text + '（' + done + '/' + total + '，' + pct + '%）');
        }

        function ajax(action, data){
            data = data || {};
            data.action = action;
            data._ajax_nonce = WSM.nonce;
            data.source = WSM.source;
            data.wsm_user = WSM.user;
            data.wsm_pass = WSM.pass;
            return $.post(ajaxurl, data);
        }

        function failMsg(xhr){
            var m = '请求失败';
            if (xhr && xhr.responseJSON && xhr.responseJSON.data) m += '：' + xhr.responseJSON.data;
            else if (xhr && xhr.status) m += '（HTTP ' + xhr.status + '，可能是源站超时或服务器超时）';
            return m;
        }

        /* ---- 检测连接 ---- */
        $('#wsm_btn_test').on('click', function(){
            WSM.source = $.trim($('#wsm_source').val());
            WSM.user = $.trim($('#wsm_user').val());
            WSM.pass = $.trim($('#wsm_pass').val());
            if (!WSM.source) { alert('请先填源站点地址。'); return; }
            $('#wsm_test_result').text('检测中…');
            ajax('wsm_test', {}).done(function(res){
                if (res.success) {
                    var d = res.data;
                    $('#wsm_test_result').html(
                        '连接成功：' + $('<div>').text(d.name || '').html() +
                        '，文章 ' + d.post_count + ' 篇' +
                        (d.edit_ok ? '，账号验证通过（可搬运草稿/私密内容）' : '（未登录，只能搬运公开内容）')
                    );
                    log('检测成功：' + (d.name || '') + '，文章 ' + d.post_count + ' 篇' + (d.edit_ok ? '，已登录源站' : '，未登录'), 'ok');
                } else {
                    $('#wsm_test_result').text('检测失败：' + (res.data || ''));
                    log('检测失败：' + (res.data || ''), 'err');
                }
            }).fail(function(xhr){
                $('#wsm_test_result').text('检测失败');
                log(failMsg(xhr), 'err');
            });
        });

        /* ---- 停止 / 清空 ---- */
        $('#wsm_btn_stop').on('click', function(){
            WSM.stop = true;
            log('已请求停止，当前批次完成后停下。');
        });

        $('#wsm_btn_reset').on('click', function(){
            if (!confirm('清空后，下次搬运会重新导入全部内容（可能产生重复文章），确定吗？')) return;
            ajax('wsm_reset', {}).done(function(res){
                if (res.success) { log('搬运记录已清空。', 'ok'); $('#wsm_log').text('记录已清空，等待开始…'); setProgress(0, 0, '就绪。'); }
                else log('清空失败：' + (res.data || ''), 'err');
            });
        });

        /* ---- 修复文章作者 ---- */
        $('#wsm_btn_fix_authors').on('click', function(){
            if (WSM.running) return;
            WSM.source = $.trim($('#wsm_source').val());
            WSM.user = $.trim($('#wsm_user').val());
            WSM.pass = $.trim($('#wsm_pass').val());
            if (!WSM.source) { alert('请先填源站点地址。'); return; }
            WSM.running = true;
            $('#wsm_btn_start').prop('disabled', true);
            $('#wsm_btn_fix_authors').prop('disabled', true);
            $('#wsm_log').text('');
            log('开始修复文章作者：' + WSM.source);
            var offset = 0, updated = 0, skipped = 0, failed = 0;
            (function batch(){
                ajax('wsm_fix_authors', { offset: offset }).done(function(res){
                    if (!res.success) { log('修复失败：' + (res.data || ''), 'err'); return fixDone(); }
                    var d = res.data;
                    updated += d.updated; skipped += d.skipped; failed += d.failed;
                    offset = d.next_offset;
                    setProgress(offset, d.total || offset, '修复作者中');
                    if (d.log) d.log.forEach(function(m){ log(m, m.indexOf('失败') >= 0 ? 'err' : ''); });
                    if (d.has_more) batch();
                    else { log('作者修复完成：更新 ' + updated + ' 篇，未变 ' + skipped + ' 篇，失败 ' + failed + ' 篇。', 'ok'); fixDone(); }
                }).fail(function(xhr){ log(failMsg(xhr), 'err'); fixDone(); });
            })();
            function fixDone(){
                WSM.running = false;
                $('#wsm_btn_start').prop('disabled', false);
                $('#wsm_btn_fix_authors').prop('disabled', false);
                setProgress(0, 0, '就绪。');
            }
        });

        /* ---- 开始搬运 ---- */
        $('#wsm_btn_start').on('click', function(){
            if (WSM.running) return;
            WSM.source = $.trim($('#wsm_source').val());
            WSM.user = $.trim($('#wsm_user').val());
            WSM.pass = $.trim($('#wsm_pass').val());
            WSM.batch = parseInt($('#wsm_batch').val(), 10) || 5;
            if (!WSM.source) { alert('请先填源站点地址。'); return; }
            WSM.running = true; WSM.stop = false;
            $('#wsm_btn_start').prop('disabled', true);
            $('#wsm_btn_stop').prop('disabled', false);
            $('#wsm_log').text('');
            log('开始搬运：' + WSM.source);
            runSteps();
        });

        function finish(){
            WSM.running = false;
            $('#wsm_btn_start').prop('disabled', false);
            $('#wsm_btn_stop').prop('disabled', true);
            setProgress(WSM.total, WSM.total, WSM.stop ? '已停止。' : '搬运完成。');
            log(WSM.stop ? '已停止。' : '全部完成。', 'ok');
        }

        /* 步骤链：分类标签 -> 文章 -> 页面 -> 自定义类型 -> 媒体库 -> 内链替换 */
        function runSteps(){
            var steps = [];
            if ($('#wsm_do_terms').is(':checked')) steps.push(stepTerms);
            if ($('#wsm_do_posts').is(':checked')) steps.push(function(cb){ stepType('post', '文章', cb); });
            if ($('#wsm_do_pages').is(':checked')) steps.push(function(cb){ stepType('page', '页面', cb); });
            if ($('#wsm_do_cpts').is(':checked')) steps.push(stepCpts);
            if ($('#wsm_do_media_lib').is(':checked')) steps.push(stepMediaLib);
            if ($('#wsm_do_links').is(':checked')) steps.push(stepLinks);
            var i = 0;
            (function next(){
                if (WSM.stop || i >= steps.length) return finish();
                steps[i++](next);
            })();
        }

        function stepTerms(cb){
            log('正在搬运分类和标签…');
            ajax('wsm_import_terms', {}).done(function(res){
                if (!res.success) { log('分类标签失败：' + (res.data || ''), 'err'); return finish(); }
                log('分类 ' + res.data.cats + ' 个，标签 ' + res.data.tags + ' 个。', 'ok');
                cb();
            }).fail(function(xhr){ log(failMsg(xhr), 'err'); finish(); });
        }

        function stepType(type, label, cb){
            var page = 1, totalPages = 1, imported = 0, skipped = 0;
            log('正在搬运' + label + '…');
            (function batch(){
                if (WSM.stop) return finish();
                ajax('wsm_import_type', { post_type: type, page: page, per_page: WSM.batch, localize: $('#wsm_do_localize').is(':checked') ? 1 : 0 })
                .done(function(res){
                    if (!res.success) { log(label + '失败：' + (res.data || ''), 'err'); return finish(); }
                    var d = res.data;
                    imported += d.imported; skipped += d.skipped;
                    totalPages = d.total_pages || 1;
                    setProgress(page, totalPages, '搬运' + label + '中');
                    if (d.log) d.log.forEach(function(m){ log(m, m.indexOf('失败') >= 0 ? 'err' : ''); });
                    if (d.media_failed > 0) log(label + '本批有 ' + d.media_failed + ' 个媒体下载失败，已保留原链接。', 'err');
                    if (page < totalPages) { page++; batch(); }
                    else { log(label + '完成：新增 ' + imported + '，跳过 ' + skipped + '。', 'ok'); cb(); }
                }).fail(function(xhr){ log(failMsg(xhr), 'err'); finish(); });
            })();
        }

        function stepCpts(cb){
            ajax('wsm_get_types', {}).done(function(res){
                if (!res.success) { log('获取自定义类型失败：' + (res.data || ''), 'err'); return finish(); }
                var types = res.data.types || [];
                if (!types.length) { log('没有可搬运的自定义文章类型。'); return cb(); }
                var i = 0;
                (function next(){
                    if (WSM.stop || i >= types.length) return cb();
                    var t = types[i++];
                    log('正在搬运自定义类型：' + t.name + '…');
                    stepType(t.slug, t.name, next);
                })();
            }).fail(function(xhr){ log(failMsg(xhr), 'err'); finish(); });
        }

        function stepMediaLib(cb){
            var page = 1, totalPages = 1, imported = 0;
            log('正在搬运源站媒体库…');
            (function batch(){
                if (WSM.stop) return finish();
                ajax('wsm_import_media', { page: page, per_page: 10 })
                .done(function(res){
                    if (!res.success) { log('媒体库失败：' + (res.data || ''), 'err'); return finish(); }
                    var d = res.data;
                    imported += d.imported;
                    totalPages = d.total_pages || 1;
                    setProgress(page, totalPages, '搬运媒体库中');
                    if (d.log) d.log.forEach(function(m){ log(m, m.indexOf('失败') >= 0 ? 'err' : ''); });
                    if (page < totalPages) { page++; batch(); }
                    else { log('媒体库完成：新增 ' + imported + ' 个文件。', 'ok'); cb(); }
                }).fail(function(xhr){ log(failMsg(xhr), 'err'); finish(); });
            })();
        }

        function stepLinks(cb){
            var offset = 0, replaced = 0;
            log('正在替换文章内链…');
            (function batch(){
                if (WSM.stop) return finish();
                ajax('wsm_replace_links', { offset: offset })
                .done(function(res){
                    if (!res.success) { log('内链替换失败：' + (res.data || ''), 'err'); return finish(); }
                    var d = res.data;
                    replaced += d.replaced;
                    offset = d.next_offset;
                    if (d.log) d.log.forEach(function(m){ log(m, ''); });
                    if (d.has_more) batch();
                    else { log('内链替换完成，共处理 ' + replaced + ' 篇文章。', 'ok'); cb(); }
                }).fail(function(xhr){ log(failMsg(xhr), 'err'); finish(); });
            })();
        }
    });
    </script>
    <?php
}

/* ============================================================
 * AJAX 注册与通用工具
 * ============================================================ */

add_action('wp_ajax_wsm_test', 'wsm_ajax_test');
add_action('wp_ajax_wsm_import_terms', 'wsm_ajax_import_terms');
add_action('wp_ajax_wsm_import_type', 'wsm_ajax_import_type');
add_action('wp_ajax_wsm_get_types', 'wsm_ajax_get_types');
add_action('wp_ajax_wsm_import_media', 'wsm_ajax_import_media');
add_action('wp_ajax_wsm_replace_links', 'wsm_ajax_replace_links');
add_action('wp_ajax_wsm_fix_authors', 'wsm_ajax_fix_authors');
add_action('wp_ajax_wsm_reset', 'wsm_ajax_reset');

function wsm_check() {
    check_ajax_referer('wsm_nonce');
    if (!current_user_can('manage_options')) {
        wp_send_json_error('没有权限。');
    }
}

/** 整理源站地址，去掉末尾斜杠 */
function wsm_source_base() {
    $src = isset($_POST['source']) ? esc_url_raw(wp_unslash($_POST['source'])) : '';
    return untrailingslashit($src);
}

/** 读本次请求的源站登录信息（不保存到数据库） */
function wsm_auth_header() {
    $u = isset($_POST['wsm_user']) ? sanitize_text_field(wp_unslash($_POST['wsm_user'])) : '';
    $p = isset($_POST['wsm_pass']) ? sanitize_text_field(wp_unslash($_POST['wsm_pass'])) : '';
    if ($u === '' || $p === '') {
        return array();
    }
    return array('Authorization' => 'Basic ' . base64_encode($u . ':' . $p));
}

/**
 * 向源站发 GET 请求，返回 ['body' => 解析后的数据, 'total' => X-WP-Total, 'total_pages' => X-WP-TotalPages]
 * 出错时返回 WP_Error
 */
function wsm_remote_get($url) {
    $resp = wp_remote_get($url, array(
        'timeout'     => 30,
        'headers'     => wsm_auth_header(),
        'redirection' => 3,
    ));
    if (is_wp_error($resp)) {
        return $resp;
    }
    $code = (int) wp_remote_retrieve_response_code($resp);
    if ($code === 401 || $code === 403) {
        return new WP_Error('wsm_auth', '源站拒绝访问（HTTP ' . $code . '），请检查用户名和应用密码，或源站可能关闭了 REST API。');
    }
    if ($code === 404) {
        return new WP_Error('wsm_404', '源站接口不存在（HTTP 404），请确认地址是 WordPress 站点且 REST API 已开启。');
    }
    if ($code < 200 || $code >= 300) {
        return new WP_Error('wsm_http', '源站返回 HTTP ' . $code . '。');
    }
    $body = wp_remote_retrieve_body($resp);
    $data = json_decode($body, true);
    if ($data === null && trim($body) !== '') {
        return new WP_Error('wsm_json', '源站返回的不是 JSON，可能是源站装了安全插件拦截了 REST API。');
    }
    return array(
        'body'        => $data,
        'total'       => (int) wp_remote_retrieve_header($resp, 'x-wp-total'),
        'total_pages' => (int) wp_remote_retrieve_header($resp, 'x-wp-totalpages'),
    );
}

function wsm_get_opt($key) {
    $v = get_option($key, array());
    return is_array($v) ? $v : array();
}

function wsm_append_log($msg) {
    $log = get_option(WSM_OPT_LOG, array());
    if (!is_array($log)) {
        $log = array();
    }
    $log[] = current_time('mysql') . ' ' . $msg;
    update_option(WSM_OPT_LOG, array_slice($log, -200), false);
}

/* ---- 检测连接 ---- */
function wsm_ajax_test() {
    wsm_check();
    $base = wsm_source_base();
    if ($base === '') {
        wp_send_json_error('请填写源站点地址。');
    }
    $index = wsm_remote_get($base . '/wp-json/');
    if (is_wp_error($index)) {
        wp_send_json_error($index->get_error_message());
    }
    $info = $index['body'];
    if (!is_array($info) || empty($info['namespaces']) || !in_array('wp/v2', (array) $info['namespaces'], true)) {
        wp_send_json_error('该地址不是 WordPress 站点，或 REST API 未开启。');
    }
    $posts = wsm_remote_get($base . '/wp-json/wp/v2/posts?per_page=1');
    if (is_wp_error($posts)) {
        wp_send_json_error($posts->get_error_message());
    }
    // 试一下 edit 上下文，判断账号是否有效
    $edit_ok = false;
    if (!empty(wsm_auth_header())) {
        $edit = wsm_remote_get($base . '/wp-json/wp/v2/posts?per_page=1&context=edit');
        $edit_ok = !is_wp_error($edit);
    }
    wp_send_json_success(array(
        'name'       => isset($info['name']) ? $info['name'] : '',
        'post_count' => $posts['total'],
        'edit_ok'    => $edit_ok,
    ));
}

/* ---- 清空搬运记录 ---- */
function wsm_ajax_reset() {
    wsm_check();
    delete_option(WSM_OPT_MEDIA_MAP);
    delete_option(WSM_OPT_POST_MAP);
    delete_option(WSM_OPT_LINK_MAP);
    delete_option(WSM_OPT_TERM_MAP);
    delete_option(WSM_OPT_AUTHOR_MAP);
    delete_option(WSM_OPT_LOG);
    wp_send_json_success(true);
}

/* ============================================================
 * 分类与标签
 * ============================================================ */

function wsm_ajax_import_terms() {
    wsm_check();
    $base = wsm_source_base();
    $map = wsm_get_opt(WSM_OPT_TERM_MAP);
    $cats = 0;
    $tags = 0;

    // 分类：先全部建好（不设父级），再补父级关系
    $cat_items = array();
    $page = 1;
    while (true) {
        $r = wsm_remote_get($base . '/wp-json/wp/v2/categories?per_page=100&page=' . $page . '&hide_empty=false');
        if (is_wp_error($r)) {
            wp_send_json_error($r->get_error_message());
        }
        $items = is_array($r['body']) ? $r['body'] : array();
        if (empty($items)) {
            break;
        }
        $cat_items = array_merge($cat_items, $items);
        if ($page >= max(1, $r['total_pages'])) {
            break;
        }
        $page++;
    }
    foreach ($cat_items as $c) {
        $key = 'cat_' . (int) $c['id'];
        if (isset($map[$key])) {
            continue;
        }
        $name = html_entity_decode(wp_strip_all_tags($c['name']), ENT_QUOTES, 'UTF-8');
        $r = wp_insert_term($name, 'category', array(
            'slug'        => sanitize_title($c['slug']),
            'description' => isset($c['description']) ? wp_strip_all_tags($c['description']) : '',
        ));
        if (is_wp_error($r)) {
            if (isset($r->error_data['term_exists'])) {
                $map[$key] = (int) $r->error_data['term_exists'];
            } else {
                continue;
            }
        } else {
            $map[$key] = (int) $r['term_id'];
        }
        $cats++;
    }
    // 补父级
    foreach ($cat_items as $c) {
        if (empty($c['parent'])) {
            continue;
        }
        $child = isset($map['cat_' . (int) $c['id']]) ? $map['cat_' . (int) $c['id']] : 0;
        $parent = isset($map['cat_' . (int) $c['parent']]) ? $map['cat_' . (int) $c['parent']] : 0;
        if ($child && $parent) {
            wp_update_term($child, 'category', array('parent' => $parent));
        }
    }

    // 标签
    $page = 1;
    while (true) {
        $r = wsm_remote_get($base . '/wp-json/wp/v2/tags?per_page=100&page=' . $page . '&hide_empty=false');
        if (is_wp_error($r)) {
            wp_send_json_error($r->get_error_message());
        }
        $items = is_array($r['body']) ? $r['body'] : array();
        if (empty($items)) {
            break;
        }
        foreach ($items as $t) {
            $key = 'tag_' . (int) $t['id'];
            if (isset($map[$key])) {
                continue;
            }
            $name = html_entity_decode(wp_strip_all_tags($t['name']), ENT_QUOTES, 'UTF-8');
            $r2 = wp_insert_term($name, 'post_tag', array('slug' => sanitize_title($t['slug'])));
            if (is_wp_error($r2)) {
                if (isset($r2->error_data['term_exists'])) {
                    $map[$key] = (int) $r2->error_data['term_exists'];
                } else {
                    continue;
                }
            } else {
                $map[$key] = (int) $r2['term_id'];
            }
            $tags++;
        }
        if ($page >= max(1, $r['total_pages'])) {
            break;
        }
        $page++;
    }

    update_option(WSM_OPT_TERM_MAP, $map, false);
    wsm_append_log('分类标签：新增分类 ' . $cats . ' 个，标签 ' . $tags . ' 个。');
    wp_send_json_success(array('cats' => $cats, 'tags' => $tags));
}

/* ============================================================
 * 媒体下载到本地 + 内容链接本地化
 * ============================================================ */

/** 是否媒体文件链接 */
function wsm_is_media_url($url) {
    $path = parse_url($url, PHP_URL_PATH);
    if (!$path) {
        return false;
    }
    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    $exts = explode(',', WSM_MEDIA_EXTS);
    return in_array($ext, $exts, true);
}

/**
 * 把一个远程媒体 URL 下载到本站媒体库。
 * 成功返回 ['url' => 新 URL, 'id' => 附件 ID]，失败返回 WP_Error。
 * 同一个 URL 只下载一次（查映射表）。
 */
function wsm_sideload($url) {
    $map = wsm_get_opt(WSM_OPT_MEDIA_MAP);
    if (isset($map[$url])) {
        return $map[$url];
    }
    $site_host = parse_url(home_url(), PHP_URL_HOST);
    $url_host = parse_url($url, PHP_URL_HOST);
    if ($url_host === $site_host) {
        return array('url' => $url, 'id' => 0);
    }

    require_once ABSPATH . 'wp-admin/includes/media.php';
    require_once ABSPATH . 'wp-admin/includes/file.php';
    require_once ABSPATH . 'wp-admin/includes/image.php';

    $path = parse_url($url, PHP_URL_PATH);
    $filename = sanitize_file_name(basename($path ? $path : 'file'));
    if ($filename === '' || $filename === '.' || strpos($filename, '.') === false) {
        return new WP_Error('wsm_name', '无法从链接取文件名：' . $url);
    }

    $tmp = download_url($url, 180);
    if (is_wp_error($tmp)) {
        return new WP_Error('wsm_dl', '下载失败（' . $tmp->get_error_message() . '）：' . $url);
    }
    $file = array('name' => $filename, 'tmp_name' => $tmp);
    $id = media_handle_sideload($file, 0);
    if (is_wp_error($id)) {
        if (file_exists($tmp)) {
            @unlink($tmp);
        }
        return new WP_Error('wsm_side', '写入媒体库失败（' . $id->get_error_message() . '）：' . $url);
    }
    $new = array('url' => wp_get_attachment_url($id), 'id' => (int) $id);
    $map[$url] = $new;
    update_option(WSM_OPT_MEDIA_MAP, $map, false);
    return $new;
}

/**
 * 把内容里的图片、视频等媒体链接下载到本地并替换为本地链接。
 * 返回 ['content' => 处理后的内容, 'downloaded' => 成功数, 'failed' => 失败数, 'failed_urls' => []]
 */
function wsm_localize_content($content) {
    $downloaded = 0;
    $failed = 0;
    $failed_urls = array();
    $found = array();

    // src / href / poster 属性
    if (preg_match_all('#(?:src|href|poster)\s*=\s*["\']([^"\']+)["\']#i', $content, $m)) {
        foreach ($m[1] as $u) {
            $found[] = html_entity_decode($u, ENT_QUOTES, 'UTF-8');
        }
    }
    // srcset 属性：逗号分隔，每段第一个是 URL
    if (preg_match_all('#srcset\s*=\s*["\']([^"\']+)["\']#i', $content, $m)) {
        foreach ($m[1] as $set) {
            foreach (explode(',', $set) as $part) {
                $part = trim($part);
                if ($part === '') {
                    continue;
                }
                $bits = preg_split('/\s+/', $part);
                $found[] = html_entity_decode($bits[0], ENT_QUOTES, 'UTF-8');
            }
        }
    }
    // Gutenberg 图片块 JSON 参数里的 url
    if (preg_match_all('#"url"\s*:\s*"([^"]+)"#i', $content, $m)) {
        foreach ($m[1] as $u) {
            $found[] = html_entity_decode($u, ENT_QUOTES, 'UTF-8');
        }
    }

    $found = array_unique(array_filter($found));
    $todo = array();
    foreach ($found as $u) {
        if (!preg_match('#^https?://#i', $u)) {
            continue;
        }
        if (!wsm_is_media_url($u)) {
            continue;
        }
        $todo[] = $u;
    }
    // 先替换长的，避免短链接误伤长链接
    usort($todo, function ($a, $b) {
        return strlen($b) - strlen($a);
    });

    foreach ($todo as $u) {
        $r = wsm_sideload($u);
        if (is_wp_error($r)) {
            $failed++;
            $failed_urls[] = $u;
            continue;
        }
        if (!empty($r['id'])) {
            $downloaded++;
        }
        if ($r['url'] !== $u) {
            $content = str_replace($u, $r['url'], $content);
            // 同时替换 HTML 转义过的形式
            $content = str_replace(esc_url($u), $r['url'], $content);
        }
    }

    return array(
        'content'     => $content,
        'downloaded'  => $downloaded,
        'failed'      => $failed,
        'failed_urls' => $failed_urls,
    );
}

/* ============================================================
 * 文章 / 页面 / 自定义类型搬运
 * ============================================================ */

/** 取源站公开的自定义文章类型（排除内置的 post / page / attachment） */
function wsm_ajax_get_types() {
    wsm_check();
    $base = wsm_source_base();
    $r = wsm_remote_get($base . '/wp-json/wp/v2/types');
    if (is_wp_error($r)) {
        wp_send_json_error($r->get_error_message());
    }
    $types = array();
    if (is_array($r['body'])) {
        foreach ($r['body'] as $slug => $t) {
            if (in_array($slug, array('post', 'page', 'attachment', 'wp_block', 'wp_template', 'wp_navigation', 'wp_global_styles'), true)) {
                continue;
            }
            if (empty($t['rest_base'])) {
                continue;
            }
            $types[] = array('slug' => $t['rest_base'], 'name' => isset($t['name']) ? $t['name'] : $slug);
        }
    }
    wp_send_json_success(array('types' => $types));
}

/**
 * 把源站作者映射到本站用户：源站作者 ID => 本站用户 ID。
 * 先查映射表，再按 slug / 登录名找本站已有用户，找不到就新建（用户名用源站 slug，显示名用源站名字，角色作者，随机密码）。
 * 取不到作者信息时回退到当前操作用户。
 */
function wsm_map_author($base, $source_author_id, $embedded_author) {
    $fallback = get_current_user_id();
    if ($source_author_id <= 0 && empty($embedded_author)) {
        return $fallback;
    }
    $map = wsm_get_opt(WSM_OPT_AUTHOR_MAP);
    if ($source_author_id > 0 && isset($map[$source_author_id])) {
        $uid = (int) $map[$source_author_id];
        if (get_user_by('id', $uid)) {
            return $uid;
        }
    }
    $author = $embedded_author;
    if (empty($author) && $source_author_id > 0) {
        $r = wsm_remote_get($base . '/wp-json/wp/v2/users/' . $source_author_id);
        if (!is_wp_error($r) && is_array($r['body'])) {
            $author = $r['body'];
        }
    }
    if (empty($author)) {
        return $fallback;
    }
    $slug = sanitize_title(isset($author['slug']) ? $author['slug'] : '');
    $name = isset($author['name']) ? html_entity_decode(wp_strip_all_tags($author['name']), ENT_QUOTES, 'UTF-8') : '';
    if ($slug === '') {
        $slug = 'author' . (int) $source_author_id;
    }
    $user = get_user_by('slug', $slug);
    if (!$user) {
        $user = get_user_by('login', $slug);
    }
    if ($user) {
        if ($source_author_id > 0) {
            $map[$source_author_id] = (int) $user->ID;
            update_option(WSM_OPT_AUTHOR_MAP, $map, false);
        }
        return (int) $user->ID;
    }
    $uid = wp_insert_user(array(
        'user_login'    => $slug,
        'user_nicename' => $slug,
        'display_name'  => $name !== '' ? $name : $slug,
        'user_pass'     => wp_generate_password(16, true, true),
        'role'          => 'author',
    ));
    if (is_wp_error($uid)) {
        return $fallback;
    }
    if ($source_author_id > 0) {
        $map[$source_author_id] = (int) $uid;
        update_option(WSM_OPT_AUTHOR_MAP, $map, false);
    }
    return (int) $uid;
}

function wsm_ajax_import_type() {
    wsm_check();
    $base = wsm_source_base();
    $type = isset($_POST['post_type']) ? sanitize_key(wp_unslash($_POST['post_type'])) : 'post';
    $page = isset($_POST['page']) ? max(1, (int) $_POST['page']) : 1;
    $per_page = isset($_POST['per_page']) ? max(1, min(20, (int) $_POST['per_page'])) : 5;
    $localize = !empty($_POST['localize']);

    $rest_base = ($type === 'post') ? 'posts' : (($type === 'page') ? 'pages' : $type);
    $use_edit = !empty(wsm_auth_header());
    $ctx = $use_edit ? 'edit' : 'view';
    $status = $use_edit ? 'publish,draft,pending,private' : 'publish';

    $url = $base . '/wp-json/wp/v2/' . $rest_base
        . '?per_page=' . $per_page . '&page=' . $page
        . '&orderby=date&order=asc&context=' . $ctx . '&status=' . $status . '&_embed=author';
    $r = wsm_remote_get($url);
    if (is_wp_error($r)) {
        wp_send_json_error($r->get_error_message());
    }
    $items = is_array($r['body']) ? $r['body'] : array();
    $total_pages = max(1, $r['total_pages']);

    $post_map = wsm_get_opt(WSM_OPT_POST_MAP);
    $link_map = wsm_get_opt(WSM_OPT_LINK_MAP);
    $term_map = wsm_get_opt(WSM_OPT_TERM_MAP);
    $imported = 0;
    $skipped = 0;
    $media_failed = 0;
    $log = array();

    foreach ($items as $item) {
        $old_id = (int) $item['id'];
        if (isset($post_map[$old_id])) {
            $skipped++;
            continue;
        }
        $title = isset($item['title']['raw']) ? $item['title']['raw']
            : html_entity_decode(wp_strip_all_tags($item['title']['rendered']), ENT_QUOTES, 'UTF-8');
        $content = isset($item['content']['raw']) ? $item['content']['raw'] : $item['content']['rendered'];
        $excerpt = isset($item['excerpt']['raw']) ? $item['excerpt']['raw']
            : wp_strip_all_tags($item['excerpt']['rendered']);

        if ($localize) {
            $loc = wsm_localize_content($content);
            $content = $loc['content'];
            $media_failed += $loc['failed'];
            foreach ($loc['failed_urls'] as $fu) {
                $log[] = '媒体下载失败，已保留原链接：' . $fu;
            }
        }

        $status_map = array(
            'publish' => 'publish',
            'draft'   => 'draft',
            'pending' => 'pending',
            'private' => 'private',
        );
        $new_status = isset($status_map[$item['status']]) ? $status_map[$item['status']] : 'publish';

        // 作者：按源站同步（源站没有同名用户时自动新建），取不到时用当前操作用户
        $author_id = wsm_map_author($base, isset($item['author']) ? (int) $item['author'] : 0, isset($item['_embedded']['author'][0]) ? $item['_embedded']['author'][0] : null);

        $postarr = array(
            'post_type'    => $type,
            'post_title'   => $title,
            'post_content' => $content,
            'post_excerpt' => $excerpt,
            'post_status'  => $new_status,
            'post_date'    => $item['date'],
            'post_date_gmt' => isset($item['date_gmt']) ? $item['date_gmt'] : '',
            'post_name'    => sanitize_title($item['slug']),
            'post_author'  => $author_id,
        );
        // 分类 / 标签（只对文章类型）
        if ($type === 'post') {
            $cats = array();
            foreach ((array) $item['categories'] as $cid) {
                if (isset($term_map['cat_' . (int) $cid])) {
                    $cats[] = $term_map['cat_' . (int) $cid];
                }
            }
            if (!empty($cats)) {
                $postarr['post_category'] = $cats;
            }
            $tag_names = array();
            foreach ((array) $item['tags'] as $tid) {
                if (isset($term_map['tag_' . (int) $tid])) {
                    $term = get_term($term_map['tag_' . (int) $tid], 'post_tag');
                    if ($term && !is_wp_error($term)) {
                        $tag_names[] = $term->name;
                    }
                }
            }
            if (!empty($tag_names)) {
                $postarr['tags_input'] = $tag_names;
            }
        }

        $new_id = wp_insert_post($postarr, true);
        if (is_wp_error($new_id)) {
            $log[] = '导入失败：' . $title . '（' . $new_id->get_error_message() . '）';
            continue;
        }
        update_post_meta($new_id, '_wsm_source_id', $old_id);
        $post_map[$old_id] = (int) $new_id;
        if (!empty($item['link'])) {
            $link_map[$item['link']] = get_permalink($new_id);
        }
        $imported++;

        // 特色图片
        if (!empty($item['featured_media'])) {
            $fm = wsm_remote_get($base . '/wp-json/wp/v2/media/' . (int) $item['featured_media']);
            if (!is_wp_error($fm) && !empty($fm['body']['source_url'])) {
                $dl = wsm_sideload($fm['body']['source_url']);
                if (!is_wp_error($dl) && !empty($dl['id'])) {
                    set_post_thumbnail($new_id, $dl['id']);
                    if (!empty($fm['body']['alt_text'])) {
                        update_post_meta($dl['id'], '_wp_attachment_image_alt', sanitize_text_field($fm['body']['alt_text']));
                    }
                } else {
                    $media_failed++;
                    $log[] = '特色图片下载失败，已跳过：' . $title;
                }
            }
        }
    }

    update_option(WSM_OPT_POST_MAP, $post_map, false);
    update_option(WSM_OPT_LINK_MAP, $link_map, false);
    wsm_append_log('搬运 ' . $type . ' 第 ' . $page . ' 页：新增 ' . $imported . '，跳过 ' . $skipped . '。');
    wp_send_json_success(array(
        'imported'    => $imported,
        'skipped'     => $skipped,
        'media_failed' => $media_failed,
        'total_pages' => $total_pages,
        'log'         => $log,
    ));
}

/* ---- 修复已搬文章的作者：按每篇文章存的源站 ID 去源站取作者，重新映射 ---- */
function wsm_ajax_fix_authors() {
    wsm_check();
    $base = wsm_source_base();
    if ($base === '') {
        wp_send_json_error('请填写源站点地址。');
    }
    $offset = isset($_POST['offset']) ? max(0, (int) $_POST['offset']) : 0;
    $batch = 10;
    $statuses = array('publish', 'draft', 'pending', 'private', 'future');
    $all = get_posts(array(
        'post_type'      => array('post', 'page'),
        'posts_per_page' => -1,
        'meta_key'       => '_wsm_source_id',
        'fields'         => 'ids',
        'post_status'    => $statuses,
    ));
    $total = count($all);
    $q = new WP_Query(array(
        'post_type'      => array('post', 'page'),
        'posts_per_page' => $batch,
        'offset'         => $offset,
        'orderby'        => 'ID',
        'order'          => 'ASC',
        'meta_key'       => '_wsm_source_id',
        'fields'         => 'ids',
        'post_status'    => $statuses,
        'no_found_rows'  => true,
    ));
    $updated = 0;
    $skipped = 0;
    $failed = 0;
    $log = array();
    foreach ($q->posts as $pid) {
        $old_id = (int) get_post_meta($pid, '_wsm_source_id', true);
        $post = get_post($pid);
        if (!$post || $old_id <= 0) {
            $skipped++;
            continue;
        }
        $rest = ($post->post_type === 'page') ? 'pages' : 'posts';
        $r = wsm_remote_get($base . '/wp-json/wp/v2/' . $rest . '/' . $old_id . '?_embed=author');
        if (is_wp_error($r) || empty($r['body']) || !is_array($r['body'])) {
            $failed++;
            $log[] = '源站找不到文章 #' . $old_id . '（' . $post->post_title . '），已跳过。';
            continue;
        }
        $item = $r['body'];
        $uid = wsm_map_author($base, isset($item['author']) ? (int) $item['author'] : 0, isset($item['_embedded']['author'][0]) ? $item['_embedded']['author'][0] : null);
        if ((int) $post->post_author === $uid) {
            $skipped++;
            continue;
        }
        $ok = wp_update_post(array('ID' => $pid, 'post_author' => $uid), true);
        if (is_wp_error($ok)) {
            $failed++;
            $log[] = '更新失败：' . $post->post_title;
        } else {
            $updated++;
        }
    }
    $next_offset = $offset + count($q->posts);
    wp_send_json_success(array(
        'updated'     => $updated,
        'skipped'     => $skipped,
        'failed'      => $failed,
        'total'       => $total,
        'next_offset' => $next_offset,
        'has_more'    => $next_offset < $total,
        'log'         => $log,
    ));
}

/* ============================================================
 * 源站媒体库搬运 + 文章内链替换
 * ============================================================ */

function wsm_ajax_import_media() {
    wsm_check();
    $base = wsm_source_base();
    $page = isset($_POST['page']) ? max(1, (int) $_POST['page']) : 1;
    $per_page = isset($_POST['per_page']) ? max(1, min(20, (int) $_POST['per_page'])) : 10;

    $use_edit = !empty(wsm_auth_header());
    $ctx = $use_edit ? 'edit' : 'view';
    $r = wsm_remote_get($base . '/wp-json/wp/v2/media?per_page=' . $per_page . '&page=' . $page . '&orderby=date&order=asc&context=' . $ctx);
    if (is_wp_error($r)) {
        wp_send_json_error($r->get_error_message());
    }
    $items = is_array($r['body']) ? $r['body'] : array();
    $total_pages = max(1, $r['total_pages']);
    $imported = 0;
    $log = array();

    foreach ($items as $m) {
        if (empty($m['source_url'])) {
            continue;
        }
        $mime = isset($m['mime_type']) ? $m['mime_type'] : '';
        if (strpos($mime, 'image/') !== 0 && strpos($mime, 'video/') !== 0 && strpos($mime, 'audio/') !== 0 && $mime !== 'application/pdf') {
            continue;
        }
        $dl = wsm_sideload($m['source_url']);
        if (is_wp_error($dl)) {
            $log[] = '媒体下载失败：' . $m['source_url'];
            continue;
        }
        if (empty($dl['id'])) {
            continue;
        }
        $imported++;
        $title = isset($m['title']['rendered']) ? wp_strip_all_tags($m['title']['rendered']) : '';
        $caption = isset($m['caption']['rendered']) ? wp_strip_all_tags($m['caption']['rendered']) : '';
        $upd = array('ID' => $dl['id']);
        if ($title !== '') {
            $upd['post_title'] = $title;
        }
        if ($caption !== '') {
            $upd['post_excerpt'] = $caption;
        }
        wp_update_post($upd);
        if (!empty($m['alt_text'])) {
            update_post_meta($dl['id'], '_wp_attachment_image_alt', sanitize_text_field($m['alt_text']));
        }
    }

    wsm_append_log('搬运媒体库第 ' . $page . ' 页：新增 ' . $imported . ' 个文件。');
    wp_send_json_success(array(
        'imported'    => $imported,
        'total_pages' => $total_pages,
        'log'         => $log,
    ));
}

function wsm_ajax_replace_links() {
    wsm_check();
    $offset = isset($_POST['offset']) ? max(0, (int) $_POST['offset']) : 0;
    $batch = 20;
    $link_map = wsm_get_opt(WSM_OPT_LINK_MAP);
    if (empty($link_map)) {
        wp_send_json_success(array('replaced' => 0, 'next_offset' => 0, 'has_more' => false, 'log' => array('没有可替换的内链记录。')));
    }
    // 按旧链接长度倒序，避免短链接误伤长链接
    uksort($link_map, function ($a, $b) {
        return strlen($b) - strlen($a);
    });

    $post_map = wsm_get_opt(WSM_OPT_POST_MAP);
    $new_ids = array_values($post_map);
    $slice = array_slice($new_ids, $offset, $batch);
    $replaced = 0;
    $log = array();
    foreach ($slice as $pid) {
        $post = get_post($pid);
        if (!$post) {
            continue;
        }
        $new_content = str_replace(array_keys($link_map), array_values($link_map), $post->post_content);
        if ($new_content !== $post->post_content) {
            wp_update_post(array('ID' => $pid, 'post_content' => $new_content));
            $replaced++;
        }
    }
    $next_offset = $offset + count($slice);
    $has_more = $next_offset < count($new_ids);
    if (!$has_more) {
        wsm_append_log('内链替换完成，共处理 ' . $replaced . ' 篇文章。');
    }
    wp_send_json_success(array(
        'replaced'    => $replaced,
        'next_offset' => $next_offset,
        'has_more'    => $has_more,
        'log'         => $log,
    ));
}
