<?php

declare(strict_types=1);

namespace Orchestra\Members;

use LogicException;
use Orchestra\Core\Dependencies;
use Orchestra\Core\Plugin as CorePlugin;
use Orchestra\Core\Ui\Menu;
use Orchestra\Core\Ui\MenuItem;
use Orchestra\Email\Plugin as EmailPlugin;
use Orchestra\Members\Account\MemberCreator;
use Orchestra\Members\Account\RoleRemovalCleanup;
use Orchestra\Members\Admin\MembersPage;
use Orchestra\Members\Admin\ProfileSection;
use Orchestra\Members\Admin\UserListColumn;
use Orchestra\Members\Deletion\DeletionNotice;
use Orchestra\Members\Deletion\DeletionRequestRepository;
use Orchestra\Members\Deletion\MemberDeletion;
use Orchestra\Members\Email\DeletionRequestEmail;
use Orchestra\Members\Email\MemberEmailGroups;
use Orchestra\Members\Privacy\PersonalData;
use Orchestra\Members\Profile\ProfileFields;
use Orchestra\Members\Profile\ProfileRepository;
use Orchestra\Members\Profile\ProfileSettings;
use Orchestra\Members\Status\LoginBlocker;
use Orchestra\Members\Status\StatusHints;
use Orchestra\Members\Status\StatusService;
use Orchestra\Members\Ui\MembersShortcode;
use Orchestra\Members\Ui\MembersView;
use Orchestra\Members\Ui\DeletionController;
use Orchestra\Members\Ui\NewMemberController;
use Orchestra\Members\Ui\NewMemberView;
use Orchestra\Members\Ui\ProfileController;
use Orchestra\Members\Ui\ProfileFieldsController;
use Orchestra\Members\Ui\ProfileFieldsView;
use Orchestra\Members\Ui\ProfileShortcode;
use Orchestra\Members\Ui\StatusController;
use YahnisElsts\PluginUpdateChecker\v5\PucFactory;

final class Plugin
{
    /** The version in the plugin header, checked by orchestra-core's {@see Dependencies}. */
    public const VERSION = '0.28.0';

    /** Plugins and minimum versions without which this plugin stays switched off. */
    public const REQUIRES = [CorePlugin::class => '0.24.0'];

    /** Optional plugins and the minimum versions their integration needs. */
    public const SUPPORTS = [EmailPlugin::class => '0.14.0'];

    /**
     * Update metadata, attached to every GitHub release by build-plugin.sh. This download link
     * always points to the latest release and, unlike the GitHub API, has no rate limit for
     * requests without a token.
     */
    private const UPDATE_METADATA_URL =
        'https://github.com/TheRacoonOfDeath/orchestra-members/releases/latest/download/update.json';

    private static ?self $instance = null;

    private readonly ProfileFields $fields;
    private readonly ProfileRepository $profiles;
    private readonly MemberDirectory $directory;
    private readonly StatusService $status;
    private readonly MembersService $members;

    private function __construct(private readonly string $pluginFile)
    {
        $this->fields = new ProfileFields();
        $this->profiles = new ProfileRepository($this->fields);
        $this->directory = new MemberDirectory($this->profiles);
        $this->status = new StatusService($this->profiles);
        $this->members = new MembersService($this->directory, $this->profiles, $this->fields);
    }

    public static function boot(string $pluginFile): self
    {
        if (self::$instance === null) {
            self::$instance = new self($pluginFile);
            self::$instance->register();
        }

        return self::$instance;
    }

    /**
     * The running plugin. Other plugins use it to access {@see MembersService}.
     */
    public static function instance(): self
    {
        return self::$instance ?? throw new LogicException('orchestra-members is not loaded.');
    }

    public function members(): MembersService
    {
        return $this->members;
    }

    private function register(): void
    {
        $this->registerUpdateChecker();
        \add_action('init', [$this, 'loadTextDomain'], 0);

        // Blocking inactive members must not depend on orchestra-core being active.
        (new LoginBlocker($this->profiles))->register();

        \add_action('plugins_loaded', [$this, 'registerFeatures']);
    }

    /**
     * The language is chosen in orchestra-core (`Orchestra\Core\Ui\Language`).
     *
     * @internal Hooked to `init`, before anything is translated.
     */
    public function loadTextDomain(): void
    {
        $directory = \dirname(\plugin_basename($this->pluginFile)) . '/languages';
        \load_plugin_textdomain('orchestra-members', false, $directory);
    }

    /**
     * @internal Hooked to `plugins_loaded`, when orchestra-core is guaranteed to be loaded if active.
     */
    public function registerFeatures(): void
    {
        if (!\class_exists(Dependencies::class)) { // orchestra-core older than 0.24
            \add_action('admin_notices', [$this, 'renderMissingCoreNotice']);
            return;
        }
        if (!Dependencies::check(self::class, [MembersShortcode::TAG, ProfileShortcode::TAG])) {
            return;
        }

        \add_action('orchestra_core_register_capabilities', [Capabilities::class, 'register']);
        \add_action('init', [$this, 'keepEarlierProfileFields']);
        \add_action('user_register', [$this, 'announceNewMember']);
        $requests = new DeletionRequestRepository();
        $deletion = new MemberDeletion($requests);
        (new PersonalData($this->profiles, $this->fields, $requests))->register();
        (new RoleRemovalCleanup($this->profiles))->register();
        \add_action('deleted_user', [$requests, 'forgetRequester']);
        // orchestra-email is optional.
        if (MemberEmailGroups::available()) {
            (new MemberEmailGroups($this->directory, $this->profiles))->register();
            (new DeletionRequestEmail(EmailPlugin::instance()->email(), $requests))->register();
        }

        $view = new MembersView(
            $this->directory,
            $this->profiles,
            $this->status,
            $this->fields,
            $deletion,
            new StatusHints($this->status)
        );
        $fieldsView = new ProfileFieldsView($this->fields);
        $profileSettings = new ProfileSettings();
        $newView = new NewMemberView();
        (new NewMemberController(new MemberCreator()))->register();
        (new StatusController($this->status))->register();
        (new DeletionController($deletion))->register();
        (new ProfileController($this->profiles, $this->fields, $profileSettings))->register();
        (new ProfileFieldsController($this->fields, $this->profiles))->register();
        (new MembersShortcode($view, $fieldsView, $newView))->register();
        (new ProfileShortcode($this->profiles, $this->fields, $profileSettings))->register();
        \add_action(Menu::REGISTER_ACTION, [$this, 'registerMenuItems']);

        if (\is_admin()) {
            (new MembersPage($view, $fieldsView, $newView))->register();
            (new ProfileSection($this->profiles, $this->fields, $profileSettings))->register();
            (new UserListColumn($this->profiles))->register();
            (new DeletionNotice($requests))->register();
        }
    }

    /**
     * @internal Hooked to `init`, after the translations are loaded.
     */
    public function keepEarlierProfileFields(): void
    {
        $this->fields->keepEarlierDefaults(fn (): bool => $this->directory->members([], true) !== []);
    }

    /**
     * @internal Hooked to `user_register`.
     */
    public function announceNewMember(int $userId): void
    {
        \do_action(MembersService::ACTION_ACTIVATED, $userId);
    }

    /**
     * @internal Hooked to `orchestra_core_register_menu_items`.
     */
    public function registerMenuItems(Menu $menu): void
    {
        $menu->add(new MenuItem(
            MembersShortcode::TAG,
            \__('Members', 'orchestra-members'),
            \__('Who plays in the orchestra.', 'orchestra-members'),
            static fn (int $userId): bool => \user_can($userId, Capabilities::DIRECTORY_READ),
            40
        ));
        $menu->add(new MenuItem(
            ProfileShortcode::TAG,
            \__('My profile', 'orchestra-members'),
            \__('Your name, email address, password and orchestra details.', 'orchestra-members'),
            static fn (int $userId): bool => \user_can($userId, Capabilities::PROFILE_EDIT, $userId),
            90
        ));
    }

    /**
     * @internal Hooked to `admin_notices`.
     */
    public function renderMissingCoreNotice(): void
    {
        echo '<div class="notice notice-error"><p>'
            . \esc_html__('Orchestra Members requires Orchestra Core 0.24 or later to be active.', 'orchestra-members')
            . '</p></div>';
    }

    private function registerUpdateChecker(): void
    {
        PucFactory::buildUpdateChecker(self::UPDATE_METADATA_URL, $this->pluginFile, 'orchestra-members');
    }
}
