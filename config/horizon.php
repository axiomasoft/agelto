<?php

declare(strict_types=1);

use App\Enums\Procurement\Process\Delivery\HorizonRole;
use App\Enums\Procurement\Process\Delivery\ProcessQueue;
use App\Enums\Procurement\Process\Delivery\ProcessSupervisor;
use App\Repositories\Procurement\Ai\Execution\ExtractionQueueGroup;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Str;

$extractionQueues = env('PROCESS_AI_SUBTYPE_QUEUES', false) ? ExtractionQueueGroup::queues() : [];

$prepareProcesses = (int) env('HORIZON_PREPARE_MAX_PROCESSES', 2);
$local = env('APP_ENV') === 'local';

return [

    /*
    |--------------------------------------------------------------------------
    | Horizon Name
    |--------------------------------------------------------------------------
    |
    | This name appears in notifications and in the Horizon UI. Unique names
    | can be useful while running multiple instances of Horizon within an
    | application, allowing you to identify the Horizon you're viewing.
    |
    */

    'name' => env('HORIZON_NAME'),

    /*
    |--------------------------------------------------------------------------
    | Horizon Domain
    |--------------------------------------------------------------------------
    |
    | This is the subdomain where Horizon will be accessible from. If this
    | setting is null, Horizon will reside under the same domain as the
    | application. Otherwise, this value will serve as the subdomain.
    |
    */

    'domain' => env('HORIZON_DOMAIN'),

    /*
    |--------------------------------------------------------------------------
    | Horizon Path
    |--------------------------------------------------------------------------
    |
    | This is the URI path where Horizon will be accessible from. Feel free
    | to change this path to anything you like. Note that the URI will not
    | affect the paths of its internal API that aren't exposed to users.
    |
    */

    'path' => env('HORIZON_PATH', 'horizon'),

    /*
    |--------------------------------------------------------------------------
    | Horizon Environment
    |--------------------------------------------------------------------------
    |
    | Allows splitting worker containers (e.g. "production-core", "local-core",
    | and Zero-Secrets "prepare") without duplicating queue definitions.
    |
    */

    'env' => env('HORIZON_ENV'),

    /*
    |--------------------------------------------------------------------------
    | Horizon Role
    |--------------------------------------------------------------------------
    |
    | Logical worker role ("core" or "prepare") used for role-scoped health
    | checks and Zero-Secrets isolation.
    |
    */

    'role' => env('HORIZON_ROLE'),

    /*
    |--------------------------------------------------------------------------
    | Horizon Redis Connection
    |--------------------------------------------------------------------------
    |
    | This is the name of the Redis connection where Horizon will store the
    | meta information required for it to function. It includes the list
    | of supervisors, failed jobs, job metrics, and other information.
    |
    */

    'use' => 'default',

    /*
    |--------------------------------------------------------------------------
    | Horizon Redis Prefix
    |--------------------------------------------------------------------------
    |
    | This prefix will be used when storing all Horizon data in Redis. You
    | may modify the prefix when you are running multiple installations
    | of Horizon on the same server so that they don't have problems.
    |
    */

    'prefix' => env(
        'HORIZON_PREFIX',
        Str::slug((string) env('APP_NAME', 'laravel'), '_').'_horizon:'
    ),

    /*
    |--------------------------------------------------------------------------
    | Horizon Route Middleware
    |--------------------------------------------------------------------------
    |
    | These middleware will get attached onto each Horizon route, giving you
    | the chance to add your own middleware to this list or change any of
    | the existing middleware. Or, you can simply stick with this list.
    |
    */

    'middleware' => [
        'web',
        AuthenticateSession::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Queue Wait Time Thresholds
    |--------------------------------------------------------------------------
    |
    | This option allows you to configure when the LongWaitDetected event
    | will be fired. Every connection / queue combination may have its
    | own, unique threshold (in seconds) before this event is fired.
    |
    */

    'waits' => [
        'redis:default' => 60,
        ProcessQueue::Acquisition->waitKey() => 60,
        ProcessQueue::Publication->waitKey() => 60,
        ProcessQueue::Listing->waitKey() => 120,
        ProcessQueue::Prepare->waitKey() => 120,
        ProcessQueue::Download->waitKey() => 120,
        ProcessQueue::Ai->waitKey() => 120,
        ...array_fill_keys(array_map(static fn (string $queue): string => ProcessQueue::Ai->connection()->value.':'.$queue, $extractionQueues), 120),
    ],

    /*
    |--------------------------------------------------------------------------
    | Job Trimming Times
    |--------------------------------------------------------------------------
    |
    | Here you can configure for how long (in minutes) you desire Horizon to
    | persist the recent and failed jobs. Typically, recent jobs are kept
    | for one hour while all failed jobs are stored for an entire week.
    |
    */

    'trim' => [
        'recent' => 60,
        'pending' => 60,
        'completed' => 60,
        'recent_failed' => 2880,
        'failed' => 2880,
        'monitored' => 10080,
    ],

    /*
    |--------------------------------------------------------------------------
    | Silenced Jobs
    |--------------------------------------------------------------------------
    |
    | Silencing a job will instruct Horizon to not place the job in the list
    | of completed jobs within the Horizon dashboard. This setting may be
    | used to fully remove any noisy jobs from the completed jobs list.
    |
    */

    'silenced' => [
        // App\Jobs\ExampleJob::class,
    ],

    'silenced_tags' => [
        // 'notifications',
    ],

    /*
    |--------------------------------------------------------------------------
    | Metrics
    |--------------------------------------------------------------------------
    |
    | Here you can configure how many snapshots should be kept to display in
    | the metrics graph. This will get used in combination with Horizon's
    | `horizon:snapshot` schedule to define how long to retain metrics.
    |
    */

    'metrics' => [
        'trim_snapshots' => [
            'job' => 24,
            'queue' => 24,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Fast Termination
    |--------------------------------------------------------------------------
    |
    | When this option is enabled, Horizon's "terminate" command will not
    | wait on all of the workers to terminate unless the --wait option
    | is provided. Fast termination can shorten deployment delay by
    | allowing a new instance of Horizon to start while the last
    | instance will continue to terminate each of its workers.
    |
    */

    'fast_termination' => false,

    /*
    |--------------------------------------------------------------------------
    | Memory Limit (MB)
    |--------------------------------------------------------------------------
    |
    | This value describes the maximum amount of memory the Horizon master
    | supervisor may consume before it is terminated and restarted. For
    | configuring these limits on your workers, see the next section.
    |
    */

    'memory_limit' => 128,

    /*
    |--------------------------------------------------------------------------
    | Queue Worker Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may define the queue worker settings used by your application
    | in all environments. These supervisors and settings handle all your
    | queued jobs and will be provisioned by Horizon during deployment.
    |
    */

    // Procurement retries belong to the durable Process ledger and recovery scanners.
    // Horizon delivers each wake once; JobRetryContractGuardTest protects this ownership.
    'defaults' => [
        'supervisor-1' => [
            'connection' => 'redis',
            'queue' => ['default'],
            'balance' => 'auto',
            'autoScalingStrategy' => 'time',
            'maxProcesses' => 1,
            'maxTime' => 3600,
            'maxJobs' => 500,
            'memory' => 128,
            'tries' => 1,
            'timeout' => 60,
            'nice' => 0,
        ],

        // Process delivery supervisors: ExecuteWorkJob — единственная queue delivery.
        // `tries: 1`: бизнес-retry принадлежит durable ledger, не Horizon. `timeout` — fallback
        // bound, а не второй таймер поверх public job timeout: job < timeout < retry_after
        // connection < lease (`StageQueueMap` сверяет цепочку с process.queues). maxProcesses = C+1,
        // authority остаётся ledger. Horizon stop_grace_period >= 370s (max timeout 340 + 30)
        // задаётся compose/deploy и должен покрывать самый долгий supervisor.
        ProcessSupervisor::Listing->value => [
            'connection' => ProcessQueue::Listing->connection()->value,
            'queue' => [ProcessQueue::Listing->value],
            'balance' => 'auto',
            'autoScalingStrategy' => 'time',
            'maxProcesses' => 3,
            'maxTime' => 3600,
            'maxJobs' => 500,
            'memory' => 128,
            'tries' => 1,
            'timeout' => 280,
            'nice' => 0,
        ],

        ProcessSupervisor::Acquisition->value => [
            'connection' => ProcessQueue::Acquisition->connection()->value,
            'queue' => [ProcessQueue::Acquisition->value],
            'balance' => 'auto',
            'autoScalingStrategy' => 'time',
            'maxProcesses' => 5,
            'maxTime' => 3600,
            'maxJobs' => 500,
            'memory' => 128,
            'tries' => 1,
            'timeout' => 120,
            'nice' => 0,
        ],

        ProcessSupervisor::Download->value => [
            'connection' => ProcessQueue::Download->connection()->value,
            'queue' => [ProcessQueue::Download->value],
            'balance' => 'auto',
            'autoScalingStrategy' => 'time',
            'maxProcesses' => (int) env('HORIZON_DOWNLOAD_MAX_PROCESSES', 10),
            'maxTime' => 3600,
            'maxJobs' => 500,
            'memory' => 256,
            'tries' => 1,
            'timeout' => 380,
            'nice' => 0,
        ],

        ProcessSupervisor::Prepare->value => [
            'connection' => ProcessQueue::Prepare->connection()->value,
            'queue' => [ProcessQueue::Prepare->value],
            'balance' => 'auto',
            'autoScalingStrategy' => 'time',
            'maxProcesses' => (int) env('HORIZON_PREPARE_MAX_PROCESSES', 8),
            'maxTime' => 3600,
            'maxJobs' => 500,
            'memory' => 512,
            'tries' => 1,
            'timeout' => 340,
            'nice' => 0,
        ],

        ProcessSupervisor::Ai->value => [
            'connection' => ProcessQueue::Ai->connection()->value,
            'queue' => [...$extractionQueues, ProcessQueue::Ai->value],
            'balance' => $extractionQueues !== [] ? 'off' : 'auto',
            'autoScalingStrategy' => 'time',
            'maxProcesses' => (int) env('HORIZON_AI_MAX_PROCESSES', 24),
            'maxTime' => 3600,
            'maxJobs' => 500,
            'memory' => 512,
            'tries' => 1,
            'timeout' => 420,
            'nice' => 0,
        ],

        ProcessSupervisor::Publication->value => [
            'connection' => ProcessQueue::Publication->connection()->value,
            'queue' => [ProcessQueue::Publication->value],
            'balance' => 'auto',
            'autoScalingStrategy' => 'time',
            'maxProcesses' => (int) env('HORIZON_PUBLICATION_MAX_PROCESSES', 6),
            'maxTime' => 3600,
            'maxJobs' => 500,
            'memory' => 256,
            'tries' => 1,
            'timeout' => 180,
            'nice' => 0,
        ],
    ],

    'environments' => [
        'production' => [
            'supervisor-1' => [
                'maxProcesses' => 10,
                'balanceMaxShift' => 1,
                'balanceCooldown' => 3,
            ],
        ],

        'production-core' => [
            'supervisor-1' => [
                'maxProcesses' => 10,
                'balanceMaxShift' => 1,
                'balanceCooldown' => 3,
            ],
            ProcessSupervisor::Prepare->value => [
                'maxProcesses' => 0,
            ],
        ],

        'local' => [
            'supervisor-1' => [
                'maxProcesses' => 3,
            ],
        ],

        'local-core' => [
            ProcessSupervisor::Download->value => [
                'sleep' => 1,
            ],
            // `horizon` container runs with mem_limit=12g and PHP_MEMORY_LIMIT=512M alongside download/listing/publication workers.
            ProcessSupervisor::Ai->value => [
                'maxProcesses' => (int) env('HORIZON_AI_MAX_PROCESSES', 16),
            ],
            'supervisor-1' => [
                'maxProcesses' => 3,
            ],
            ProcessSupervisor::Prepare->value => [
                'maxProcesses' => 0,
            ],
        ],

        HorizonRole::Prepare->value => [
            'supervisor-1' => [
                'maxProcesses' => 0,
            ],
            ProcessSupervisor::Listing->value => [
                'maxProcesses' => 0,
            ],
            ProcessSupervisor::Acquisition->value => [
                'maxProcesses' => 0,
            ],
            ProcessSupervisor::Download->value => [
                'maxProcesses' => 0,
            ],
            // `horizon-prepare` container runs with mem_limit=4g while BoundedToolProcess allows up to 2 GiB per converter child.
            ProcessSupervisor::Prepare->value => [
                'maxProcesses' => $prepareProcesses,
                'minProcesses' => $local ? max(1, min(2, $prepareProcesses)) : 1,
                'sleep' => $local ? 1 : 3,
            ],
            ProcessSupervisor::Ai->value => [
                'maxProcesses' => 0,
            ],
            ProcessSupervisor::Publication->value => [
                'maxProcesses' => 0,
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | File Watcher Configuration
    |--------------------------------------------------------------------------
    |
    | The following list of directories and files will be watched when using
    | the `horizon:listen` command. Whenever any directories or files are
    | changed, Horizon will automatically restart to apply all changes.
    |
    */

    'watch' => [
        'app',
        'bootstrap',
        'config/**/*.php',
        'database/**/*.php',
        'public/**/*.php',
        'resources/**/*.php',
        'routes',
        'composer.lock',
        'composer.json',
        '.env',
    ],
];
