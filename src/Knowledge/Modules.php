<?php

namespace AskRex\Knowledge;

/**
 * The modules (functional areas) of the backoffice and of the field app (app_api) that Jira tickets are grouped by in
 * the Ask REX knowledge base. A copy of REX's Assistant\Knowledge\Modules: change both together.
 * repos: the repositories whose files count for the module, default BACKOFFICE_REPOS; app modules (app_*) use
 * APP_REPOS, so app and backoffice files with the same name (Controller/Location.php) are kept apart.
 * paths: regexes on the path inside the repository of files a ticket's commits changed.
 * words: lower-case words and phrases that point to the module in a ticket's title and text.
 */
class Modules
{
    public const BACKOFFICE_REPOS = ['backoffice', 'shared-library'];
    public const APP_REPOS = ['app_api', 'web_app'];

    public const ALL = [
        'locations' => [
            'name' => 'Locations and clusters',
            'description' => 'Stores (locations), location clusters/lists, chains, location types, pioneer locations, GPS.',
            'paths' => ['#MasterDataManagement/Location(ListImport)?\.php#', '#Helper/Location(Matcher)?\.php#', '#Plugin/Import/Location\.php#',
                '#BusinessAdministration/(LocationType|Chain|PioneerLocations)\.php#', '#Controller/Api/Location\.php#'],
            'words' => ['location', 'locations', 'store', 'stores', 'cluster', 'clusters', 'location list', 'chain', 'chains', 'pioneer',
                'gps', 'coordinates', 'address', 'location type'],
        ],
        'location_meta' => [
            'name' => 'Location meta',
            'description' => 'Extra fields per location: simple and structured meta types, scopes, entries, Location Meta node (backoffice and app), meta import/export.',
            // Also the app: the Location Meta node runs there and its entries are saved by app_api.
            'repos' => ['backoffice', 'shared-library', 'app_api'],
            'paths' => ['#MetaManagement\.php#', '#Controller/Api/LocationMeta\.php#', '#Plugin/Import/LocationMetaData\.php#',
                '#Plugin/Export/MetaData\.php#', '#LocationMeta(Options)?\.vue#', '#migrations/.*location_meta#',
                '#FlowPlugins/location_meta\.js#', '#locationMetaSummary#'],
            'words' => ['location meta', 'meta data', 'metadata', 'meta management', 'meta type', 'meta field', 'store info', 'global meta',
                'client meta', 'project meta', 'location_meta'],
        ],
        'units' => [
            'name' => 'Units, products and unit meta',
            'description' => 'Units (products/SKUs), unit types, unit meta, activity (product) lists, unit flows.',
            'paths' => ['#MasterDataManagement/Unit\.php#', '#Controller/Api/Unit(Meta)?\.php#', '#Plugin/Import/Unit\.php#',
                '#BusinessAdministration/Unittype\.php#'],
            'words' => ['unit', 'units', 'sku', 'skus', 'product', 'products', 'unit meta', 'unit type', 'activity list', 'product list',
                'unit flow', 'ean', 'barcode'],
        ],
        'forms' => [
            'name' => 'Activities and forms',
            'description' => 'Activities, form based questionnaires, questions, tabs, question types, publishing versions.',
            'paths' => ['#Controller/Formeditor(ImportExport)?\.php#', '#Helper/Survey\.php#', '#Project/Survey\.php#', '#Project/Checklist\.php#'],
            'words' => ['form', 'forms', 'question', 'questions', 'questionnaire', 'survey', 'activity', 'activities', 'tab', 'tabs',
                'form based', 'answer', 'answers', 'mandatory question', 'publish', 'template manager', 'template'],
        ],
        'flows' => [
            'name' => 'Flow editor and nodes',
            'description' => 'Flow based activities: flow editor, node types (photo, logic, action ...), versions. Nodes of a feature '
                . 'with its own module are described there (the Location Meta node: location_meta).',
            'paths' => ['#Controller/Floweditor\.php#', '#Helper/Floweditor\.php#', '#client/floweditor/#', '#Plugin/Event/CommonActionNode\.php#'],
            'words' => ['flow', 'flows', 'node', 'nodes', 'flow editor', 'floweditor', 'flow based', 'action node', 'photo node', 'unit flow'],
        ],
        'logic' => [
            'name' => 'Logic and conditions',
            'description' => 'Show/hide logic of activities and questions, logic nodes, activity list conditions, dynamic lists.',
            'paths' => ['#ConditionsManager\.vue#', '#FlowLogicOptions\.vue#', '#ActionOptions\.vue#'],
            'words' => ['logic', 'condition', 'conditions', 'show when', 'hide when', 'logic node', 'branching', 'dynamic list', 'skip logic'],
        ],
        'project_setup' => [
            'name' => 'Campaigns, projects and settings',
            'description' => 'Campaigns (DB projects), projects (DB checklists), project settings, setup wizard, duplicating, archiving.',
            'paths' => ['#Project/Settings/#', '#Project/SetupWizard\.php#', '#Helper/ProjectSettings\.php#', '#ProjectManagement/(Project|Campaign)\.php#',
                '#Controller/Duplicate\.php#', '#BusinessAdministration/(ArchivedProjects|Project)\.php#'],
            'words' => ['project settings', 'setup wizard', 'campaign', 'campaigns', 'duplicate project', 'archive', 'archived', 'project setup',
                'settings'],
        ],
        'planning_board' => [
            'name' => 'Planning board',
            'description' => 'The planning board: columns, views, filters, sorting, bulk actions on calls.',
            'paths' => ['#Helper/(New)?PlanningBoard\.php#', '#PlanningBoard/Calls\.php#', '#planning_board#i'],
            'words' => ['planning board', 'planningboard', 'pre-set view', 'preset view', 'column', 'columns', 'board'],
        ],
        'planning' => [
            'name' => 'Planning items and calls',
            'description' => 'Planning items (calls/jobs): creating, scheduling, rescheduling, statuses, planning import and export.',
            'paths' => ['#ProjectManagement/Planning/#', '#Project/Planning#', '#Plugin/Import/(Planning|Calls)\.php#', '#Plugin/Export/PlanningsItems\.php#',
                '#Controller/Api/Call\.php#'],
            'words' => ['planning', 'planning item', 'planning items', 'call', 'calls', 'job', 'jobs', 'schedule', 'scheduled', 'reschedule',
                'calendar', 'planned'],
        ],
        'invites' => [
            'name' => 'Invites and auto scheduling',
            'description' => 'Inviting field users to calls, accepting/declining, invite triggers, automatic invites, job offers.',
            'paths' => ['#PlanningBoard/Invites\.php#', '#Helper/(SendPlanningItemInviteQueue|InviteeSearch|Job)\.php#', '#Portal/CalendarAndJobs\.php#'],
            'words' => ['invite', 'invites', 'invitee', 'invitees', 'auto scheduling', 'autoscheduling', 'job offer', 'accept', 'decline',
                'declined', 'trigger'],
        ],
        'quality_control' => [
            'name' => 'Quality control',
            'description' => 'Reviewing visits: approve, reject, edit answers, QC log, auto reject, client portal QC statuses.',
            'paths' => ['#PlanningBoard/QualityControl\.php#', '#Helper/QcHelper\.php#', '#BusinessAdministration/QualityControl\.php#',
                '#Plugin/Event/AutoRejectVisit\.php#', '#quality-control#', '#qc/#'],
            'words' => ['quality control', 'qc', 'approve', 'approved', 'reject', 'rejected', 'visit audit', 'approval', 'review visit'],
        ],
        // The field app (app_api: PHP JSON API /apiv2/* plus the React/jQuery views and plugins it ships to the Cordova /
        // Electron shell, which keeps everything in SQLite and works offline).
        'app_shell' => [
            'name' => 'App: shell, resources and navigation',
            'description' => 'The field app itself: offline resource bundle (code and views downloaded with checksums), start-up, menus, '
                . 'header, branding/theme, translations, settings screens, Android/iOS/Windows (Cordova, Electron) behaviour, crashes.',
            'repos' => self::APP_REPOS,
            'paths' => ['#Controller/General\.php#', '#Resources/Js/app\.(navigate|common|electron|test|disco|settings)\.js#', '#Resources/Js/compat/#',
                '#src/react/global/#', '#src/react/lib/(mountView|reactRoots|viewHelpers|features|lucideIcon)#', '#src/react/vendor\.js#',
                '#View/(base|common|frame|message|viewer)\.html#', '#src/react/views/(frame|settings_(index|account|language|toggles|permissions|bug_report))#',
                '#Resources/(Scss|Css|Assets)/#', '#Helper/Translations\.php#', '#webpack\.config\.js#'],
            // Only "app" itself: longer phrases such as "in the app" would outweigh the topic of the ticket.
            'words' => ['app', 'mobile', 'android', 'ios', 'iphone', 'ipad', 'tablet', 'device', 'devices', 'cordova',
                'electron', 'windows app', 'app version', 'app crash', 'crash', 'crashes', 'white screen', 'blank screen', 'resources', 'menu'],
        ],
        'app_login' => [
            'name' => 'App: login, account and 2FA',
            'description' => 'Logging in to the app, tokens and refresh, two-factor authentication, passwords and recovery, device id, user switch.',
            'repos' => self::APP_REPOS,
            'paths' => ['#Controller/Account\.php#', '#Helper/Token\.php#', '#Middleware\.php#', '#Resources/Js/app\.user\.js#',
                '#src/react/views/(user_|settings_2fa|settings_password)#', '#Password(Field|Requirements|ResetModal)|WizardModal#',
                '#src/react/lib/webauthn#', '#View/(user|email)/#'],
            'words' => ['two factor', 'two-factor', '2fa', 'otp', 'login screen', 'log in to the app', 'logged out', 'token', 'refresh token',
                'device id', 'impersonate', 'recovery code', 'reset password', 'forgot password'],
        ],
        'app_home' => [
            'name' => 'App: home and project lists',
            'description' => 'The app home screen (today\'s work, sync status, missions, reopened visits) and the project/client pickers.',
            'repos' => self::APP_REPOS,
            'paths' => ['#src/react/views/(home_index|projects_pick|checklists_pick)#', '#Resources/Js/app\.project\.js#', '#Controller/Client\.php#',
                '#View/(home|projects)/#'],
            'words' => ['home screen', 'project list', 'projects list', 'app home', 'today screen'],
        ],
        'app_locations' => [
            'name' => 'App: locations, picker and sync lists',
            'description' => 'Which locations the app downloads (teams, clusters, planning), the map/list picker, location details, '
                . 'pioneer locations, pin drop, location sync lists, notations.',
            'repos' => self::APP_REPOS,
            'paths' => ['#Controller/Location\.php#', '#Helper/Location\.php#', '#Resources/Js/app\.(location|synclist)\.js#',
                '#src/react/views/(locations_|syncselect_)#', '#(LocationItem|StoreLogo|Notations|CardNotations|SyncListNameModal|SyncselectTabs)\.jsx#',
                '#src/react/lib/mapMarkers#', '#View/(locations|syncselect)/#'],
            'words' => ['sync list', 'synclist', 'sync lists', 'location picker', 'pin drop', 'pindrop', 'notation', 'notations', 'map view',
                'nearby', 'pioneer location', 'location details'],
        ],
        'app_planning' => [
            'name' => 'App: planning and calendar',
            'description' => 'Planning in the app: calendar, jobs, planning jobs from the app (in-app planning), moving and deleting jobs.',
            'repos' => self::APP_REPOS,
            'paths' => ['#Controller/Planning\.php#', '#Resources/Js/app\.planning\.js#', '#src/react/views/(calendar_|locations_plan)#',
                '#RexCalendar\.jsx#', '#View/calendar/#'],
            'words' => ['calendar', 'app calendar', 'in-app planning', 'plan from app', 'plan from the app', 'plan in app', 'plan in the app',
                'planned items', 'self booking', 'move date'],
        ],
        'app_visits' => [
            'name' => 'App: check-in, check-out and visits',
            'description' => 'The visit lifecycle in the app: check-in (also online), GPS check, checkout, cancel, resume after a crash, '
                . 'reopened visits, visit history.',
            'repos' => self::APP_REPOS,
            'paths' => ['#Resources/Js/app\.(checklist|state|reopen_visits)\.js#', '#src/react/views/checklists_index/#', '#OnlineCheckinModal#',
                '#Controller/Log\.php#', '#src/react/views/(visit_history_index|history_index)#'],
            'words' => ['check-in', 'check in', 'checkin', 'checked in', 'check-out', 'check out', 'checkout', 'start visit', 'finish visit',
                'reopen', 'reopened', 'visit history', 'online check-in', 'check-in distance', 'unplanned visit'],
        ],
        'app_sync' => [
            'name' => 'App: offline storage and sync',
            'description' => 'Offline work: SQLite tables in the app, the send queue (visits sent as packages, retries with backoff), '
                . 'downloads per sync, chunked file upload, the server visit queue (visit_queue, process-visit-queue cron), resends.',
            'repos' => self::APP_REPOS,
            'paths' => ['#Resources/Js/app\.(database|sender|file|dbpatches|debugexport|logger)\.js#', '#src/react/lib/db\.js#',
                '#Controller/(Visit|File)\.php#', '#process-visit-queue#', '#src/react/views/(settings_files_|debug_)#', '#ActiveUploadModal#'],
            'words' => ['sync', 'syncing', 'synchronisation', 'synchronization', 'offline', 'pending', 'send queue', 'resend', 'not sent',
                'not synced', 'upload', 'uploading', 'visit queue', 'sqlite', 'duplicate visit', 'data loss', 'rexbu', 'packages'],
        ],
        'app_forms' => [
            'name' => 'App: forms and question types',
            'description' => 'Form based activities in the app: tabs, question types (QuestionPlugins: open, choice, yes/no, slider, '
                . 'barcode, GPS, grid, planogram ...), validation, how surveys are rendered and sent to the app.',
            'repos' => self::APP_REPOS,
            'paths' => ['#Resources/Js/app\.survey\.js#', '#Resources/Js/QuestionPlugins/#', '#src/react/views/checklists_survey#',
                '#View/checklists/survey/#', '#Controller/Checklist\.php#'],
            'words' => ['question type', 'barcode scanner', 'gps capture', 'planogram', 'slider', 'the final grid', 'dropdown with import'],
        ],
        'app_flows' => [
            'name' => 'App: flow engine and nodes',
            'description' => 'How flows run in the app: the node graph, node types (FlowPlugins: logic, yes/no, number, photo, datapoints, '
                . 'action, summary ...), response sets, sub-flows.',
            'repos' => self::APP_REPOS,
            'paths' => ['#Resources/Js/app\.flow\.js#', '#Resources/Js/FlowPlugins/#', '#src/react/views/flow_index#', '#Helper/Node\.php#',
                '#warm-checklist-cache#'],
            'words' => ['subflow', 'sub flow', 'sub-flow', 'flow in the app', 'datapoints', 'advanced input', 'response set'],
        ],
        'app_units' => [
            'name' => 'App: units and product lists',
            'description' => 'Units and activity (product) lists in the app: which units a location gets, unit select and details, '
                . 'pioneer units, unit images, last-done dates.',
            'repos' => self::APP_REPOS,
            'paths' => ['#Controller/Unit\.php#', '#Resources/Js/app\.(activity|unitimages|barcode)\.js#', '#src/react/views/checklists_unit_#',
                '#src/react/lib/unitHelpers#', '#(UnitListItem|UnitThumb|UnitChips|FinishedUnitCard)\.jsx#',
                '#FlowPlugins/(product_select|add_to_activity|numbers_for_units|sku_detail)#', '#QuestionPlugins/(sku_details|custom_unit_inputs)#'],
            'words' => ['unit list', 'unit select', 'product select', 'pioneer unit', 'last done', 'unit image', 'unit images'],
        ],
        'app_bounded' => [
            'name' => 'App: bounded (carried-over) data',
            'description' => 'Answers carried over per location or unit from earlier visits (response_sets_bounded) and shown or prefilled in the app.',
            'repos' => self::APP_REPOS,
            'paths' => ['#Controller/Bounded\.php#', '#Resources/Js/app\.bounded\.js#'],
            'words' => ['bounded', 'bounded data', 'historical data', 'previous answers', 'carried over', 'last visit data', 'prefilled'],
        ],
        'app_photos' => [
            'name' => 'App: camera, photos and image recognition',
            'description' => 'Photo, selfie and draw questions and nodes, the in-app camera (camera lite), photo upload, gallery, '
                . 'image recognition (Neurolabs, Trax).',
            'repos' => self::APP_REPOS,
            'paths' => ['#Resources/Js/app\.image\.js#', '#Controller/Gallery\.php#', '#QuestionPlugins/(foto|selfie|draw)#',
                '#FlowPlugins/(photo|image_recognition|ir_trax)#', '#src/react/views/(plugin_draw|plugin_image_recognition|debug_neurolabs)#'],
            'words' => ['camera', 'camera lite', 'selfie', 'neurolabs', 'trax', 'take a photo', 'take photo'],
        ],
        'app_reports' => [
            'name' => 'App: visit summary, reports and KPIs',
            'description' => 'The visit summary sheet, last visit report, sub-flow summaries, end-of-job KPI report and trend, AI reports.',
            'repos' => self::APP_REPOS,
            'paths' => ['#src/react/views/checklists_(summary_shared|last_visit|visit_summary|job_report)#', '#(VisitSummarySheet|EndOfJobReport|AiReports)\.jsx#',
                '#Resources/Js/app\.kpi\.js#', '#Controller/KPI\.php#', '#FlowPlugins/(kpi_node|summary_node)#', '#QuestionPlugins/visit_report#',
                '#View/checklists/visit_summary/#'],
            'words' => ['visit summary', 'last visit report', 'job report', 'end of job', 'summary node', 'kpi node', 'visit report'],
        ],
        'app_portal' => [
            'name' => 'App: expenses, payments and availability',
            'description' => 'What field users do about pay in the app: expense claims (receipts, mileage), payments, availability and absence.',
            'repos' => self::APP_REPOS,
            'paths' => ['#Controller/(ExpensesClaim|Availability)\.php#', '#src/react/views/(settings_expenses_claims_|settings_availability)#',
                '#ExpenseClaimCard\.jsx#', '#Resources/Js/app\.availability\.js#', '#View/settings/(expenses_claims|availability)/#'],
            'words' => ['availability', 'absence', 'expense claim', 'expense claims', 'mileage', 'receipt', 'receipts'],
        ],
        'app_missions' => [
            'name' => 'App: missions, news, briefing and binder',
            'description' => 'Missions (tasks and issues to fix), news posts, briefings, the binder (documents) and push notifications in the app.',
            'repos' => self::APP_REPOS,
            'paths' => ['#Controller/(Mission|Newspost|Briefing|Binder)\.php#', '#Resources/Js/app\.(mission|news|briefing|binder|tsmetrics|firebase)\.js#',
                '#src/react/views/(missions_|settings_news|binder_index)#', '#(Mission[A-Za-z]*|CardMissions|NewsCard|NewspostSheet|Briefing[A-Za-z]*)\.jsx#',
                '#src/react/lib/briefing#', '#FlowPlugins/(add_to_issues|issue_fix_|action)#', '#Helper/Push\.php#'],
            'words' => ['mission', 'missions', 'briefing', 'briefings', 'binder', 'news post', 'newspost', 'push notification', 'issue fix'],
        ],
        'imports' => [
            'name' => 'Imports',
            'description' => 'Excel/CSV imports of locations, users, units, planning, meta; import batches and scheduled imports.',
            'paths' => ['#Controller/Import\.php#', '#Plugin/Import/#', '#BusinessAdministration/ImportBatches\.php#'],
            'words' => ['import', 'imports', 'importing', 'imported', 'upload', 'import batch', 'excel import'],
        ],
        'exports' => [
            'name' => 'Exports',
            'description' => 'Exports of responses, visits, planning, photos and meta; export naming, recurrence and scheduled exports.',
            'paths' => ['#Controller/Export\.php#', '#Plugin/Export/#', '#BusinessAdministration/Export\.php#', '#Helper/ExportProgressDb\.php#'],
            'words' => ['export', 'exports', 'exporting', 'exported', 'download', 'csv', 'excel', 'recurrence', 'scheduled export'],
        ],
        'api' => [
            'name' => 'REST API',
            'description' => 'The REX REST API (/api/v1, /api/v2) for clients and integrations, tokens and scopes.',
            'paths' => ['#Controller/Api/#', '#routes/api\.php#'],
            'words' => ['api', 'endpoint', 'endpoints', 'token', 'rest', 'integration', 'webhook'],
        ],
        'users' => [
            'name' => 'Users, teams and rights',
            'description' => 'Users, roles and rights, teams, login and passwords, user import, managers.',
            'paths' => ['#MasterDataManagement/Users?(/|\.php)#', '#BusinessAdministration/UserRolesAndRights\.php#', '#Helper/User\.php#',
                '#Controller/Api/User\.php#', '#Plugin/Import/User\.php#', '#Controller/Session\.php#', '#Service/Login\.php#'],
            'words' => ['user', 'users', 'role', 'roles', 'right', 'rights', 'team', 'teams', 'login', 'password', 'permission', 'permissions',
                'account', 'field user', 'field manager', 'location manager'],
        ],
        'payroll' => [
            'name' => 'Payroll and expenses',
            'description' => 'Payroll, expense claims, variable pay, hourly registration, working hours, travel costs.',
            'paths' => ['#Helper/(PayRoll|ExpenseClaim)\.php#', '#Controller/Expenseclaimeditor\.php#', '#PlanningBoard/(ExpenseClaims|VariablePay|HourlyRegistration)\.php#',
                '#Portal/PaymentAndExpenses\.php#', '#VariablePayImportExport\.php#', '#BusinessAdministration/(PayrollServices|ExpensesClaims)\.php#',
                '#Plugin/Event/(AutoTravelExpense|HourRegistration|WorkingHours)\.php#'],
            'words' => ['payroll', 'expense', 'expenses', 'expense claim', 'variable pay', 'hourly rate', 'working hours', 'travel cost',
                'payment', 'payments', 'invoice'],
        ],
        'client_portal' => [
            'name' => 'Client portal',
            'description' => 'The client portal: what clients see of visits, results, meta and photos.',
            'paths' => ['#Controller/ClientPortal/#', '#client_portal#i'],
            'words' => ['client portal', 'portal'],
        ],
        'dashboards' => [
            'name' => 'Dashboards and reports',
            'description' => 'Project dashboards, KPIs, reports, result dashboards and their caches.',
            'paths' => ['#ProjectManagement/Dashboard#', '#Project/Dashboard/#', '#Controller/Reports\.php#', '#Helper/(DashboardSettings|ProjectResultDashboard)\.php#',
                '#Plugin/Event/Cache#', '#MasterDataManagement/Kpi\.php#'],
            'words' => ['dashboard', 'dashboards', 'report', 'reports', 'kpi', 'kpis', 'chart', 'charts', 'widget'],
        ],
        'photos' => [
            'name' => 'Photos and image recognition',
            'description' => 'Photo questions and nodes, photo gallery, photo exports, image recognition.',
            'paths' => ['#Plugin/Event/ImageRecognition\.php#', '#Helper/(PhotoResponse|Image)\.php#', '#Gallery\.php#', '#Plugin/Export/ResponsePhotos\.php#'],
            'words' => ['photo', 'photos', 'picture', 'pictures', 'image', 'images', 'gallery', 'image recognition', 'camera'],
        ],
        'notifications' => [
            'name' => 'Notifications and email',
            'description' => 'Emails, push notifications, news messages, email templates and queues.',
            'paths' => ['#Controller/Notification\.php#', '#Helper/(Notification|EmailSettings|SendQueueEmails|TriggerLocationContactMail)\.php#',
                '#BusinessAdministration/(PushNotifications|EmailServices|News|AppFooter)\.php#'],
            'words' => ['email', 'emails', 'e-mail', 'mail', 'notification', 'notifications', 'push', 'push notification', 'news'],
        ],
        'client_integrations' => [
            'name' => 'Client-specific integrations',
            'description' => 'Plugins and data feeds built for one client (Red Bull, Unilever, L\'Oreal, Telenor, Praesidium ...).',
            'paths' => ['#Plugin/Event/(Redbull|Unilever|Loreal|Telenor|EventPluginPraesidium|EventPluginSmollan|papSpecific|Rd303)#i',
                '#DataApiTemplate/RedBull#i'],
            'words' => ['red bull', 'redbull', 'unilever', 'loreal', 'l\'oreal', 'telenor', 'praesidium', 'abinbev', 'heineken'],
        ],
        'ask_rex' => [
            'name' => 'Ask REX (AI assistant)',
            'description' => 'The Ask REX assistant: chat, modes, tools, AI quality control, knowledge base.',
            'paths' => ['#Helper/Assistant/#', '#Controller/Assistant\.php#', '#View/assistant/#', '#web/js/assistant#', '#migrations/.*_ai_#'],
            'words' => ['ask rex', 'assistant', 'ai assistant', 'chatbot', 'gemini', 'claude'],
        ],
    ];

    /** Files that say nothing about the module (translations, styles, builds, dependencies). */
    public const IGNORED_PATHS = '#(^|/)(locales?|vendor|node_modules|web/css|dist|build)/|\.(min\.js|min\.css|map|lock|yml|json|md)$|composer\.|package(-lock)?\.json#i';

    /** Backoffice URL patterns => the module the page belongs to, first match wins (QC before planning). */
    private const PAGES = [
        '#quality[-_]control|/qc/|view_visit#i' => 'quality_control',
        '#/invites#i' => 'invites',
        '#expense|variable_pay|payroll|hourly#i' => 'payroll',
        '#/planning|planning-board|/calls#i' => 'planning_board',
        '#meta_management|/meta(/|$)|location_meta#i' => 'location_meta',
        '#/units|unit_lists|unittype|productlists|unit_meta#i' => 'units',
        '#/locations|location_clusters|/clusters|/chains#i' => 'locations',
        '#view_flow|floweditor|flow_templates#i' => 'flows',
        '#/survey|formeditor|/questions|/checklist#i' => 'forms',
        '#/settings|/setup|project_overview|campaign#i' => 'project_setup',
        '#import#i' => 'imports',
        '#export#i' => 'exports',
        '#/users|user_teams|rights|roles#i' => 'users',
        '#dashboard|report|kpi#i' => 'dashboards',
        '#gallery#i' => 'photos',
        '#client_portal|/cp/#i' => 'client_portal',
        '#notification|news|push#i' => 'notifications',
        '#/assistant#i' => 'ask_rex',
    ];

    /** The module of a backoffice page (URL path), or null. */
    public static function forPage(string $path): ?string
    {
        foreach (self::PAGES as $pattern => $module) {
            if (preg_match($pattern, $path)) {
                return $module;
            }
        }
        return null;
    }

    /**
     * @return array<string, string> module key => name
     */
    public static function names(): array
    {
        return array_map(function (array $module) {
            return $module['name'];
        }, self::ALL);
    }
}
