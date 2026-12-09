<?php

declare(strict_types=1);

namespace Ethersys\NettyImport\Tests\Integration;

use Ethersys\NettyImport\Importer;
use Ethersys\NettyImport\ReviewNotice;

class ReviewNoticeIntegrationTest extends WPTestCase
{
    private int $admin_id;

    protected function setUp(): void
    {
        parent::setUp();
        require_once ABSPATH . 'wp-admin/includes/user.php';
        require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
        require_once ABSPATH . 'wp-admin/includes/screen.php';
        update_option('eimn_feed_url', 'https://feed.test/netty.xml');
        delete_option(ReviewNotice::OPT_COUNT);
        $this->admin_id = (int) wp_insert_user([
            'user_login' => 'eimn_review_admin_' . wp_generate_password(6, false),
            'user_pass'  => wp_generate_password(),
            'role'       => 'administrator',
        ]);
    }

    protected function tearDown(): void
    {
        wp_delete_user($this->admin_id);
        delete_option(ReviewNotice::OPT_COUNT);
        delete_option('eimn_feed_etag');
        delete_option('eimn_feed_last_modified');
        wp_set_current_user(0);
        $GLOBALS['current_screen'] = null;
        parent::tearDown();
    }

    private function reach_threshold(): void
    {
        update_option(ReviewNotice::OPT_COUNT, ReviewNotice::THRESHOLD, false);
    }

    /**
     * @param array<string,int|string> $state
     */
    private function set_state(array $state): void
    {
        update_user_meta($this->admin_id, ReviewNotice::META_STATE, $state);
    }

    private function stub_status(int $code): \Closure
    {
        $hook = static function () use ($code) {
            return [
                'response' => ['code' => $code, 'message' => ''],
                'body'     => '',
                'headers'  => [],
                'cookies'  => [],
            ];
        };
        add_filter('pre_http_request', $hook, 10, 3);
        return $hook;
    }

    // ──── Compteur d'imports ──────────────────────────────────────────────────

    public function test_processed_import_increments_counter(): void
    {
        $hook = $this->stub_feed((string) file_get_contents(EIMN_FIXTURE_DIR . '/feed-minimal.xml'));
        Importer::run(['sync_images' => false, 'delete_missing' => false]);
        Importer::run(['sync_images' => false, 'delete_missing' => false]);
        $this->unstub_feed($hook);

        $this->assertSame(2, ReviewNotice::get_count());
    }

    public function test_not_modified_feed_does_not_increment_counter(): void
    {
        $hook = $this->stub_status(304);
        Importer::run(['sync_images' => false, 'delete_missing' => false]);
        $this->unstub_feed($hook);

        $this->assertSame(0, ReviewNotice::get_count());
    }

    public function test_failed_import_does_not_increment_counter(): void
    {
        $hook = $this->stub_status(500);
        Importer::run(['sync_images' => false, 'delete_missing' => false]);
        $this->unstub_feed($hook);

        $this->assertSame(0, ReviewNotice::get_count());
    }

    // ──── Conditions d'affichage ──────────────────────────────────────────────

    public function test_hidden_below_threshold(): void
    {
        update_option(ReviewNotice::OPT_COUNT, ReviewNotice::THRESHOLD - 1, false);

        $this->assertFalse(ReviewNotice::should_display($this->admin_id, 'dashboard'));
    }

    public function test_shown_on_dashboard_and_plugin_page_only(): void
    {
        $this->reach_threshold();

        $this->assertTrue(ReviewNotice::should_display($this->admin_id, 'dashboard'));
        $this->assertTrue(ReviewNotice::should_display($this->admin_id, 'toplevel_page_eimn-import'));
        $this->assertFalse(ReviewNotice::should_display($this->admin_id, 'dashboard-network'));
        $this->assertFalse(ReviewNotice::should_display($this->admin_id, 'edit-post'));
        $this->assertFalse(ReviewNotice::should_display($this->admin_id, 'plugins'));
    }

    public function test_hidden_without_manage_options(): void
    {
        $this->reach_threshold();
        $editor = (int) wp_insert_user([
            'user_login' => 'eimn_review_editor_' . wp_generate_password(6, false),
            'user_pass'  => wp_generate_password(),
            'role'       => 'editor',
        ]);

        $shown = ReviewNotice::should_display($editor, 'dashboard');
        wp_delete_user($editor);

        $this->assertFalse($shown);
    }

    // ──── Choix de l'utilisateur ──────────────────────────────────────────────

    public function test_later_hides_for_snooze_period(): void
    {
        $this->reach_threshold();
        ReviewNotice::record_choice($this->admin_id, 'later');

        $state = ReviewNotice::get_state($this->admin_id);
        $this->assertSame(1, $state['snoozes']);
        $this->assertGreaterThanOrEqual(time() + 29 * DAY_IN_SECONDS, $state['snoozed_until']);
        $this->assertFalse(ReviewNotice::should_display($this->admin_id, 'dashboard'));
    }

    public function test_shown_again_when_snooze_expired(): void
    {
        $this->reach_threshold();
        $this->set_state(['snoozed_until' => time() - 1, 'snoozes' => 2]);

        $this->assertTrue(ReviewNotice::should_display($this->admin_id, 'dashboard'));
    }

    public function test_hidden_forever_after_max_snoozes(): void
    {
        $this->reach_threshold();
        for ($i = 0; $i < ReviewNotice::MAX_SNOOZES; $i++) {
            ReviewNotice::record_choice($this->admin_id, 'later');
        }
        $this->set_state(['snoozed_until' => time() - 1] + ReviewNotice::get_state($this->admin_id));

        $this->assertFalse(ReviewNotice::should_display($this->admin_id, 'dashboard'));
    }

    public function test_done_hides_forever(): void
    {
        $this->reach_threshold();
        ReviewNotice::record_choice($this->admin_id, 'done');

        $this->assertSame('done', ReviewNotice::get_state($this->admin_id)['status']);
        $this->assertFalse(ReviewNotice::should_display($this->admin_id, 'dashboard'));
    }

    public function test_state_is_per_user(): void
    {
        $this->reach_threshold();
        $other = (int) wp_insert_user([
            'user_login' => 'eimn_review_admin2_' . wp_generate_password(6, false),
            'user_pass'  => wp_generate_password(),
            'role'       => 'administrator',
        ]);
        ReviewNotice::record_choice($this->admin_id, 'done');

        $shown = ReviewNotice::should_display($other, 'dashboard');
        wp_delete_user($other);

        $this->assertTrue($shown);
    }

    // ──── Lien d'avis ─────────────────────────────────────────────────────────

    public function test_review_url_prefills_rating(): void
    {
        $base = 'https://wordpress.org/support/plugin/ethersys-importer-for-modelo-netty/reviews/';

        $this->assertSame($base . '?rate=3#new-post', ReviewNotice::review_url(3));
        $this->assertSame($base . '?rate=5#new-post', ReviewNotice::review_url(0));
        $this->assertSame($base . '?rate=5#new-post', ReviewNotice::review_url(9));
    }

    public function test_review_host_is_allowed_for_redirect(): void
    {
        $url = ReviewNotice::review_url(4);
        add_filter('allowed_redirect_hosts', [ReviewNotice::class, 'allow_review_host']);
        $validated = wp_validate_redirect($url, 'fallback');
        remove_filter('allowed_redirect_hosts', [ReviewNotice::class, 'allow_review_host']);

        $this->assertSame($url, $validated);
        $this->assertSame('fallback', wp_validate_redirect($url, 'fallback'));
    }

    // ──── Rendu ───────────────────────────────────────────────────────────────

    public function test_render_outputs_notice_with_five_star_links(): void
    {
        $this->reach_threshold();
        wp_set_current_user($this->admin_id);
        set_current_screen('dashboard');

        ob_start();
        ReviewNotice::render();
        $html = (string) ob_get_clean();

        $this->assertStringContainsString('id="eimn-review-notice"', $html);
        $this->assertStringContainsString('is-dismissible', $html);
        $this->assertSame(5, substr_count($html, 'data-eimn-review="1"'));
        for ($rate = 1; $rate <= 5; $rate++) {
            $this->assertStringContainsString('rate=' . $rate . '&#038;_wpnonce=', $html);
        }
        $this->assertStringContainsString('choice=later', $html);
        $this->assertStringContainsString('choice=done', $html);
        $this->assertStringContainsString('<strong>', $html);
    }

    public function test_render_outputs_nothing_on_other_screens(): void
    {
        $this->reach_threshold();
        wp_set_current_user($this->admin_id);
        set_current_screen('edit-post');

        ob_start();
        ReviewNotice::render();
        $html = (string) ob_get_clean();

        $this->assertSame('', $html);
    }
}
