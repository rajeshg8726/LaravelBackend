<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\Jobs;
use App\Services\GeminiParserService;
use App\Services\JobVerificationService;
use App\Services\RemoteWorkClassifier;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class ScrapeAtsJobs extends Command
{
    protected $signature = 'jobs:scrape-ats
                            {--max-greenhouse=6 : How many Greenhouse jobs to add this run}
                            {--max-lever=6 : How many Lever jobs to add this run}
                            {--max-years=3 : Reject roles demanding more than this many years}
                            {--remote-only : Only accept globally-remote roles (outside India)}
                            {--remote-share=0.85 : Share of each quota reserved for globally-remote roles}';

    protected $description = 'Scrape 0-3 yr outside-India (remote-first) tech and technical support jobs from Greenhouse/Lever';

    private JobVerificationService $verifier;
    private RemoteWorkClassifier $remoteClassifier;

    /** Maximum years of experience a posting may demand. */
    private int $maxYears = 3;

    /** Cached lookup maps for LocationCat and Roles IDs. */
    private array $locationIdCache = [];
    private array $roleIdCache = [];

    public function handle(
        GeminiParserService $parser,
        JobVerificationService $verifier,
        RemoteWorkClassifier $remoteClassifier
    ) {
        $this->verifier = $verifier;
        $this->remoteClassifier = $remoteClassifier;
        $this->maxYears = max(0, (int) $this->option('max-years'));

        $this->info('Starting ATS Job Scraper...');
        $this->line("  Experience ceiling: 0-{$this->maxYears} years (intern / fresher / entry-level)");
        $this->line($this->option('remote-only')
            ? '  Mode: globally-remote roles only (outside India)'
            : '  Mode: remote-first outside India (majority globally-remote + outside-India remainder)');

        $greenhouseBoards = [
            '1047games', '10beauty', '2k', '2kvegas', '31stunion', '5minlab', '66degrees', '6sense',
            'abnormalsecurity', 'absurdventures', 'acronis', 'addepar1', 'adyen', 'aegworldwide', 'aerospike', 'affinidi',
            'affinity', 'agoda', 'airbyte', 'airtable', 'aiserajobs', 'akqa', 'allergandatalabs', 'alloy',
            'alphasense', 'altentechnologyusa', 'altium', 'amplitude', 'anchorpoint', 'andurilindustries', 'animallogicsydneyhybridusdam', 'anthropic',
            'anydesk', 'apexlogic', 'apolloio', 'appier', 'appliedintuition', 'appsflyer', 'arcadiacareers', 'archetypeentertainment',
            'arenanet', 'arkoselabs', 'armada', 'aspire', 'assembled', 'assemblyai', 'assetwatch', 'asteralabs',
            'atariinc', 'atomiccartoons', 'attune', 'aurosglobal', 'automatainc', 'avathon', 'aviatrix', 'axicorpfinancialservicesptyltd',
            'axle', 'axon', 'azragames', 'badbrain', 'banyansoftware', 'bardelentertainment', 'baton', 'beautifulai',
            'betsson', 'betterup', 'bigid', 'biltrewards', 'birdygrey', 'bitgo', 'bitreactor', 'blenheimchalcotindia',
            'blinkhealth', 'blitzapp', 'bluehole', 'bluevineindia', 'bold', 'boomentertainment', 'bottomlinetechnologies', 'brandnewschool',
            'britive', 'brooklinen', 'bseglobal', 'bulletfarm', 'bungie', 'c3iot', 'calm', 'cambridgemobiletelematics',
            'canonical', 'capco', 'cargurus', 'catdaddy', 'cavnue', 'celigo', 'cerebrassystems', 'chainguard',
            'chargepoint', 'chartboost', 'christfellowship', 'cialfo', 'clever', 'clicktherapeutics', 'closedloop', 'cloudchamberen',
            'clutch', 'coactivesystems', 'codeandtheory', 'coinbase', 'collaborativerobotics', 'commerceiq', 'conga', 'contentstack',
            'conviva', 'convoso', 'cookunity', 'coursera', 'crashplan', 'criticalmass', 'crunchyroll', 'crystaldynamics',
            'daredrop', 'databricks', 'dataiku', 'decisions', 'deepmind', 'definitivehcindia', 'delasport', 'deliveroo',
            'demandbase', 'dept', 'detroitlions', 'devrev', 'dexory', 'dialpad', 'dice', 'digicert',
            'digitalextremes', 'diligentcorporation', 'disco', 'discord', 'dmarket', 'domo', 'dots', 'dpsgames',
            'droit', 'dropbox', 'druva', 'duolingo', 'dydx', 'dynamisinc', 'earnin', 'easygo',
            'easyship', 'eclinicalsolutions', 'edglrd', 'embrace', 'encore', 'engagedmd', 'enterrasolutions', 'entrupy',
            'envoyglobalinc', 'eositsolutions', 'epicgames', 'eqvilentjobs', 'esusu', 'ethernovia', 'ethos', 'ethoslife',
            'eventbriteinc', 'everlane', 'everlaw', 'everstreamanalytics', 'evoplaygames', 'falconx', 'fandom', 'fanduel',
            'fantasticpixelcastle', 'fccincinnati', 'fictiv', 'figma', 'firaxis', 'firesprite', 'firewalk', 'fireworksai',
            'fivetran', 'flocksafety', 'fluxon', 'foratravel', 'formlabs', 'forte', 'fortra', 'fortune',
            'fourhands', 'foursquare26', 'freshprints', 'frgjobs', 'g2crowd', 'gatherai', 'genea', 'genies',
            'genpopinteractiveinc', 'gitlab', 'glance', 'gleanwork', 'globalhealthcareexchangeinc', 'globalizationpartners', 'glossgenius', 'goatgroup',
            'godaddy', 'gofundme', 'goguardian', 'gomotive', 'goodjobgames', 'goop', 'govini', 'gramgamescareers',
            'gravitywell', 'greenwaveradios', 'greenworkssunriseglobalmarketing', 'grindr', 'groupon', 'growe', 'groww', 'gruve',
            'guerrilla', 'guild', 'gusto', 'hackerrank', 'halcyon', 'hangar13', 'hardsuitlabs', 'harmonic',
            'hasbro', 'haven', 'hbstudios', 'headoutlinkedin', 'headoutreferrals', 'highdive', 'highradius', 'hightouch',
            'honor', 'hopskipdrive', 'housemarque', 'hovercraft', 'hoyoverse', 'huddle01', 'hudl', 'hunterdouglas',
            'hypixelstudios', 'ibkr', 'ibkrexternal', 'imagendarystudios', 'imply', 'imprint', 'ingenuitystudios', 'ingenuitystudiosuk',
            'inmobi', 'innophaseiot', 'innovecs', 'insomniac', 'inspiren', 'instabase', 'instacart', 'instawork',
            'interfaceai', 'interviewkickstart', 'inthepocket', 'inworldai', 'ixllearning', 'jackalypticgames', 'janestreet', 'jarofsparks',
            'jetbrains', 'jfrog', 'jumio', 'justanswer', 'kailera', 'kaleris', 'kalshi', 'kaseya',
            'kayak', 'kinetik', 'kintentinc', 'klaviyo', 'koch', 'krafton', 'kraftonamericas', 'kraftonindia',
            'kulficollective', 'laclippers', 'landor', 'launchdarkly', 'legion', 'letsgetchecked', 'levelex', 'lightforceorthodontics',
            'lilasciences', 'lindenlab', 'lirio', 'litmus46', 'liveperson', 'logicmonitor', 'lokalise', 'lovable',
            'macrometa', 'magicleapinc', 'make', 'mangopay', 'manifest', 'mark43', 'masterclass', 'matteprojects',
            'maxsecure', 'mcafee', 'mediatonic', 'meetelise', 'memryx', 'mercury', 'merqube', 'micoworks',
            'midsummerstudios', 'miqdigital', 'mitratech', 'mixpanel', 'mm', 'mobentertainment', 'mobius', 'mojangab',
            'moloco', 'moniepoint', 'monks', 'monsterenergy', 'monzo', 'moveworks', 'mozilla', 'mpowerfinancing',
            'myfitnesspal', 'myntra', 'mythicalgames', 'n26', 'ncsoftwest', 'neonkoi', 'netbrain', 'neteasegames',
            'netradyne', 'netskope', 'neuralink', 'neverforgetgames', 'newglobesandbox', 'newrelic', 'nextdoor', 'nextiva',
            'niantic', 'nice', 'nightdivestudios', 'nightfall', 'nimblegiant', 'nksecuritiesresearch', 'nomiso', 'nordeus',
            'notion', 'novo', 'nubank', 'octagon', 'ogilvy', 'okta', 'okx', 'olipop',
            'oliverplus', 'oliverseapac', 'onarchipelago', 'oneimaging', 'onelocal', 'onetrust', 'onistudios', 'openai',
            'opendoor', 'oplabs', 'oportun', 'optimism', 'orderlynetwork', 'orioninnovation', 'oshihealth', 'osmosisdex',
            'othersideentertainment', 'oura', 'outfit7', 'outschool', 'overdare', 'paciolan', 'panicbutton', 'pay2dc',
            'paypay', 'pelago', 'penninteractive', 'performio', 'perplexityai', 'perrystreetsoftware', 'philo', 'phonepe',
            'pika', 'pingidentity', 'pinterest', 'playgiginc', 'playq', 'playstationlondonstudio', 'pocketgems', 'pokemoncareers',
            'polyai', 'polygence', 'poppulo', 'porchindia', 'postman', 'powerdigitalmarketing', 'prodigal', 'profound',
            'propel', 'prophecysimpledatalabs', 'psyonix', 'pubgemea', 'pubgmadison', 'pubgsanramon', 'pubgsm', 'pubmatic',
            'pulley', 'purestorage', 'putnamassociatesllc', 'quilt', 'quince', 'quinstreet', 'rackner', 'rapp',
            'realchemistry', 'reddit', 'reltio', 'remotecom', 'resi', 'rev', 'rockstargames', 'roku',
            'roll7', 'roller', 'rtbhouse', 'rubrik', 'rushdownstudios', 'rushstreetinteractive', 'safariai', 'sagent',
            'saltxc', 'samainc', 'sambanovasystems', 'samsara', 'samsungsemiconductor', 'saturn', 'savagegamestudios', 'scaleai',
            'scoutmotors', 'seam', 'seamount', 'shein', 'shield', 'shopmy', 'shrapnelstudio', 'siei',
            'sigmacomputing', 'simplify360', 'simplisafe', 'singlestore', 'sirenopt', 'sixfold', 'skillsoft', 'skillzinc',
            'skylotechnologies', 'slice', 'smartbear', 'snapmobileinc', 'snorkelai', 'snyk', 'socialpoint', 'sofi',
            'sohohouseco', 'solsten', 'sonicwall', 'sonyinteractiveentertainmentglobal', 'sonymusicasiacareers', 'sonymusicentertainment', 'sonypicturesanimation', 'soundcloud71',
            'sourcegraph91', 'spacex', 'spauldingridge', 'specterops', 'sphereentertainment', 'splice', 'spotoncorporate', 'stabilityai',
            'stackblitz', 'stacklok', 'stage', 'starburst', 'stockx', 'stripe', 'studiokraftonboard', 'suki',
            'sumologic', 'surveymonkey', 'sustainabletalent', 'taboola', 'taketwo', 'targetbase', 'techholding', 'technisyscareers',
            'techstars57', 'tegnainc', 'tekion', 'telesign', 'tellius', 'telnyx54', 'temporaltechnologies', 'tenstorrent',
            'thatsnomoonentertainment', 'thena', 'thenewyorktimes', 'theorchard', 'thiess', 'thinkacademyus', 'thousandeyes', 'threespacelab',
            'thumbtack', 'tide', 'tminuszero', 'topspot', 'tornbannerstudios', 'towerresearchcapital', 'townsquaremedia', 'traderepublic',
            'trailerpark', 'tripledotstudios', 'tripwireinteractive', 'trove', 'trovebrands', 'truecaller', 'truefoundry', 'truelogic',
            'ttcglobal', 'turbo', 'turbotenant', 'turtlerockstudios', 'twitch', 'udemy', 'undeadlabsllc', 'unispace',
            'uniswaplabs', 'unknownworlds', 'upgrade', 'upwork', 'ushur', 'ustwogames', 'vaco', 'valtech',
            'vast', 'vaynermedia', 'vdc', 'vectornorth', 'vercel', 'verifone', 'vgw', 'vimeo',
            'virtualhealth', 'visualconcepts', 'volleythat', 'vyro', 'wargamingwelcometothejungle', 'wayve', 'well', 'wfclainc',
            'whalarinc', 'whatnot', 'whatwapp', 'wildlifestudios', 'wirewheel', 'wizardsofthecoast', 'wolfjawstudios', 'wongdoody',
            'wooga', 'woonetwork', 'workato', 'workco', 'worldsuntold', 'wrike', 'xgames', 'yext',
            'yugalabs', 'zenoti', 'zetaglobal', 'zinnia', 'zocdoc', 'zoominfo', 'zscaler', 'zuora'
        ];
        
        $leverBoards = [
            'a', 'acceldata', 'accurate', 'actian', 'aeratechnology', 'aidash', 'aifund', 'airshipsyndicate',
            'aledade', 'alictus', 'amanotes', 'analogfolk', 'anavationllc', 'animocabrands', 'aofl', 'apollographql',
            'applike', 'appzen', 'arootah', 'athena-education', 'attentive', 'avalanchestudios', 'axiomzen', 'azul',
            'balbix', 'barbaricum', 'bazaarvoice', 'beghouconsulting', 'bentoboxent', 'beyond-creative', 'bhvr', 'biggergames',
            'bigtime', 'binance', 'blackbirdinteractive', 'blinkux', 'blur', 'bold-orange', 'bonfirestudios', 'bounteous',
            'branch', 'brightedge', 'brightmachines', 'brillio-2', 'cambiumnetworks', 'cision', 'clari', 'clevertap',
            'coda', 'codecombat', 'codewaystudios', 'cognite', 'connext-network', 'convai-technologies-inc', 'conversenow', 'coupa',
            'craft', 'creadits', 'cred', 'crytek', 'cyara', 'cypher-games', 'czinger', 'dailywire',
            'dazn', 'demiurgestudios', 'disruptivegames', 'dnb', 'doola', 'doxel', 'dragonarmy', 'dreamgames',
            'dreamsports', 'drivemode', 'drivetrain', 'dynastystudios', 'easybrain', 'echtra', 'economicmodeling', 'egen',
            'elodiegames', 'employ', 'entrata', 'epifi', 'equativ', 'esper', 'explodingkittens', 'expopulus',
            'extremenetworks', 'f16y', 'fairmatic', 'fanatee', 'fanatics', 'fantasy', 'fathomradiant', 'feldinc',
            'filevine', 'finch', 'findem', 'flawlessai', 'fliff', 'flipfit', 'flowlife', 'fluence',
            'fullstacklabs', 'fyusion', 'gametime', 'golfscopeinc', 'gotogroup', 'granicus', 'hdworks', 'hhaexchange',
            'highpointaerotech', 'highspot', 'hingehealth', 'hirezstudios', 'hiver', 'hologram', 'hopelab', 'horizon',
            'hotstar', 'icertis', 'illumination', 'illumix', 'imaginitesoft', 'immutable', 'improbable', 'inflexion',
            'inkitt', 'instrument', 'instrumentl', 'ion', 'ionicpartners', 'jagex', 'jamcity', 'jar-app',
            'jellysmack', 'jiostar', 'jmawireless', 'joinzoe', 'jumpcloud', 'juno', 'kabam', 'kapwing',
            'kolibrigames', 'koombea', 'kyruushealth', 'larian', 'legacylabs', 'levelai', 'life', 'limitbreak',
            'loaded', 'loftorbital', 'loopgames', 'lumapictures', 'lunchboxentertainment', 'luni', 'm33', 'madbox',
            'madisonlogic', 'magicgames', 'magnopus', 'mashgin', 'matchgroup', 'mediaocean', 'mendix', 'metatheory',
            'metlife', 'mindtickle', 'mineral', 'minted', 'mips', 'mistplay', 'modulate', 'mountaintop',
            'nahc', 'neednova', 'netomi', 'nielsen', 'ninjavan', 'nisum', 'nium', 'noice',
            'normalyze', 'observeai', 'octopus', 'oliverwyman', 'onehouse', 'opengov', 'opinov8', 'pachama',
            'paradoxum-gg', 'parallelwireless', 'payactiv', 'paytm', 'peakgames', 'penumbrainc', 'peoplefun', 'pinegames',
            'plaid', 'plailabsinc', 'playvs', 'poki', 'portcast', 'porter', 'ppfa', 'prismlabs',
            'prodigyeducation', 'proofofplay', 'qcells', 'quixel', 'quizizz', 'rackspace', 'ramenvr', 'raptstudio',
            'redhorsecorp', 'regentcraft', 'regrello', 'reli-sh', 'remedyentertainment', 'rise', 'rivosinc', 'robomq',
            'roofstacks', 'rovio-2', 'rubyplay', 'rw1', 'safe', 'sandboxvr', 'saviynt', 'scanlinevfx',
            'scopear', 'seedify-fund', 'sesame', 'shieldai', 'shyftlabs', 'sitetracker', 'skyboxlabs', 'skydance',
            'smarsh', 'snappr', 'sofarsounds', 'sonarsource', 'sporty', 'spotify', 'sprucesystems', 'spyke-games',
            'stackblitz', 'stoic', 'storygrounds', 'sumo-digital', 'super-com', 'swissborg', 'swordhealth', 'sytac',
            'tactilegames', 'tala', 'theorycraftgames', 'thirdwavelabs', 'threatconnect', 'threattec', 'titan', 'titmouse',
            'tokenmetrics', 'toku', 'toptal', 'trackvfx', 'trendyol', 'ultra', 'umanaiainteractive', 'uniphore',
            'unknownworlds', 'upstox', 'uptycs', 'useinsider', 'varni-labs', 'vendavo', 'viacom18', 'vidsy',
            'volka', 'voodoo', 'waveapps', 'webfx', 'whoop', 'wildlight', 'wisk', 'worldmakers',
            'wr', 'xepelin', 'xsolla', 'zeeco', 'zerofox', 'zeta', 'zoox', 'zuru'
        ];

        // Shuffle lists to ensure we pull from different companies on each run
        shuffle($greenhouseBoards);
        shuffle($leverBoards);

        /*
         * ── Quota: globally-remote first, outside India only ───────────
         *
         * Pass 1 targets globally-remote roles (remote_global, outside India)
         * as the majority share (--remote-share, default 85%).
         * Pass 2 targets outside-India roles (never India) for the remainder,
         * and is skipped entirely when --remote-only is set.
         */
        $maxGreenhouse = (int) $this->option('max-greenhouse');
        $maxLever      = (int) $this->option('max-lever');
        $remoteOnly    = (bool) $this->option('remote-only');

        $greenhouseAdded = 0;
        $leverAdded = 0;
        $totalAdded = 0;

        // ── Track ONLY boards that actually yielded a result today ──
        $cacheKey = 'scraper_processed_boards_' . date('Y-m-d');
        $processedBoards = Cache::get($cacheKey, []);

        // ═══════════════════════════════════════════════════════════════
        // GREENHOUSE SCRAPING
        // ═══════════════════════════════════════════════════════════════
        [$remoteQuotaGH, $outsideIndiaQuotaGH] = $this->splitQuota($maxGreenhouse, $remoteOnly);
        $outsideAddedGH = 0;
        $remoteAddedGH = 0;

        $this->line("  Greenhouse quota: {$remoteQuotaGH} remote-global + {$outsideIndiaQuotaGH} outside-India");

        foreach ([1, 2] as $pass) {
            if ($pass === 2 && $outsideIndiaQuotaGH === 0) {
                break;
            }

            foreach ($greenhouseBoards as $board) {
                if ($greenhouseAdded >= $maxGreenhouse) break;
                if ($pass === 1 && $remoteAddedGH >= $remoteQuotaGH) break;
                if ($pass === 2 && $outsideAddedGH >= $outsideIndiaQuotaGH) break;

                if (in_array("gh_{$board}", $processedBoards)) {
                    continue;
                }

                $this->info("[Pass {$pass}] Fetching Greenhouse jobs for: {$board}");

                try {
                    $response = Http::timeout(15)->get("https://boards-api.greenhouse.io/v1/boards/{$board}/jobs");
                } catch (\Exception $e) {
                    $this->error("cURL/Connection error fetching Greenhouse board '{$board}': " . $e->getMessage());
                    continue;
                }

                if (!$response->successful()) {
                    $this->warn("Greenhouse API returned status {$response->status()} for board '{$board}'");
                    continue;
                }

                $jobs = $response->json('jobs') ?? [];

                foreach ($jobs as $job) {
                    if ($greenhouseAdded >= $maxGreenhouse) break;
                    if ($pass === 1 && $remoteAddedGH >= $remoteQuotaGH) break;
                    if ($pass === 2 && $outsideAddedGH >= $outsideIndiaQuotaGH) break;

                    $jobTitle = $job['title'] ?? '';
                    $location = $job['location']['name'] ?? '';
                    $jobUrl   = $job['absolute_url'] ?? '';

                    if (!$this->passesPreliminaryFilters($jobTitle, $location, $jobUrl, $board, $pass)) {
                        continue;
                    }

                    $this->info("Parsing matching job: {$jobTitle} ({$location})");

                    try {
                        $detailRes = Http::timeout(15)->get("https://boards-api.greenhouse.io/v1/boards/{$board}/jobs/{$job['id']}");
                    } catch (\Exception $e) {
                        $this->error("cURL/Connection error fetching Greenhouse job details: " . $e->getMessage());
                        continue;
                    }

                    if (!$detailRes->successful()) {
                        $this->warn("Greenhouse details API returned status {$detailRes->status()} for job ID {$job['id']}");
                        continue;
                    }

                    $contentHtml = $detailRes->json('content') ?? '';
                    $stored = $this->evaluateAndStoreJob($jobTitle, $location, $jobUrl, $contentHtml, $pass, $parser);
                    if ($stored === null) {
                        continue;
                    }

                    $greenhouseAdded++;
                    $totalAdded++;
                    if ($pass === 1) {
                        $remoteAddedGH++;
                    } else {
                        $outsideAddedGH++;
                    }

                    $this->info("✓ Added Greenhouse Draft ({$greenhouseAdded}/{$maxGreenhouse}) [{$stored['expCategory']}] [{$stored['workMode']}] - {$jobTitle} [{$location}]");

                    if (!in_array("gh_{$board}", $processedBoards)) {
                        $processedBoards[] = "gh_{$board}";
                        Cache::put($cacheKey, $processedBoards, now()->endOfDay());
                    }
                }
            }
        }

        // ═══════════════════════════════════════════════════════════════
        // LEVER SCRAPING
        // ═══════════════════════════════════════════════════════════════
        [$remoteQuotaLV, $outsideIndiaQuotaLV] = $this->splitQuota($maxLever, $remoteOnly);
        $outsideAddedLV = 0;
        $remoteAddedLV = 0;

        $this->line("  Lever quota: {$remoteQuotaLV} remote-global + {$outsideIndiaQuotaLV} outside-India");

        foreach ([1, 2] as $pass) {
            if ($pass === 2 && $outsideIndiaQuotaLV === 0) {
                break;
            }

            foreach ($leverBoards as $board) {
                if ($leverAdded >= $maxLever) break;
                if ($pass === 1 && $remoteAddedLV >= $remoteQuotaLV) break;
                if ($pass === 2 && $outsideAddedLV >= $outsideIndiaQuotaLV) break;

                if (in_array("lv_{$board}", $processedBoards)) {
                    continue;
                }

                $this->info("[Pass {$pass}] Fetching Lever jobs for: {$board}");

                try {
                    $response = Http::timeout(15)->get("https://api.lever.co/v0/postings/{$board}");
                } catch (\Exception $e) {
                    $this->error("cURL/Connection error fetching Lever board '{$board}': " . $e->getMessage());
                    continue;
                }

                if (!$response->successful()) {
                    $this->warn("Lever API returned status {$response->status()} for board '{$board}'");
                    continue;
                }

                $jobs = $response->json() ?? [];

                foreach ($jobs as $job) {
                    if ($leverAdded >= $maxLever) break;
                    if ($pass === 1 && $remoteAddedLV >= $remoteQuotaLV) break;
                    if ($pass === 2 && $outsideAddedLV >= $outsideIndiaQuotaLV) break;

                    $jobTitle = $job['text'] ?? '';
                    $location = $job['categories']['location'] ?? '';
                    $jobUrl   = $job['hostedUrl'] ?? '';

                    if (!$this->passesPreliminaryFilters($jobTitle, $location, $jobUrl, $board, $pass)) {
                        continue;
                    }

                    $this->info("Parsing matching Lever job: {$jobTitle} ({$location})");

                    $contentHtml = $job['descriptionPlain'] ?? $job['description'] ?? '';
                    if (isset($job['lists']) && is_array($job['lists'])) {
                        foreach ($job['lists'] as $list) {
                            $contentList = $list['content'] ?? [''];
                            if (!is_array($contentList)) {
                                $contentList = [$contentList];
                            }
                            $contentHtml .= "\n" . ($list['text'] ?? '') . "\n" . implode("\n", array_map('strip_tags', $contentList));
                        }
                    }

                    $stored = $this->evaluateAndStoreJob($jobTitle, $location, $jobUrl, $contentHtml, $pass, $parser);
                    if ($stored === null) {
                        continue;
                    }

                    $leverAdded++;
                    $totalAdded++;
                    if ($pass === 1) {
                        $remoteAddedLV++;
                    } else {
                        $outsideAddedLV++;
                    }

                    $this->info("✓ Added Lever Draft ({$leverAdded}/{$maxLever}) [{$stored['expCategory']}] [{$stored['workMode']}] - {$jobTitle} [{$location}]");

                    if (!in_array("lv_{$board}", $processedBoards)) {
                        $processedBoards[] = "lv_{$board}";
                        Cache::put($cacheKey, $processedBoards, now()->endOfDay());
                    }
                }
            }
        }

        $outsideIndiaTotal = $outsideAddedGH + $outsideAddedLV;
        $remoteTotal = $remoteAddedGH + $remoteAddedLV;
        $this->info("═══════════════════════════════════════════════");
        $this->info("Scraping complete. Added {$totalAdded} new jobs (Greenhouse: {$greenhouseAdded}, Lever: {$leverAdded}).");
        $this->info("Remote/Global: {$remoteTotal} | Outside-India: {$outsideIndiaTotal} | Boards processed today: " . count($processedBoards));
        return Command::SUCCESS;
    }

    /**
     * Runs cheap pre-detail filters (location outside India, remote pass,
     * eligible tech/support role, non-senior title, and duplicate checks).
     */
    public function passesPreliminaryFilters(
        string $jobTitle,
        string $location,
        string $jobUrl,
        string $board,
        int $pass
    ): bool {
        if ($jobTitle === '' || $jobUrl === '') {
            return false;
        }

        if (!$this->shouldAcceptLocationForPass($location, $pass)) {
            return false;
        }

        if (!$this->isTechnicalSoftwareRole($jobTitle)) {
            return false;
        }

        if ($this->isSeniorTitle($jobTitle)) {
            $this->line("   -> Skipped (title): '{$jobTitle}' is senior/leadership.");
            return false;
        }

        if (Jobs::withoutGlobalScope('published')->where('joblink', $jobUrl)->exists()) {
            return false;
        }

        if (Jobs::withoutGlobalScope('published')
            ->where('role', $jobTitle)
            ->where('title', $board)
            ->exists()
        ) {
            $this->line("   -> Skipped: Duplicate role+company combo.");
            return false;
        }

        return true;
    }

    private function classifier(): RemoteWorkClassifier
    {
        return $this->remoteClassifier ??= new RemoteWorkClassifier();
    }

    /**
     * Checks whether a location string qualifies for the given scraping pass.
     * Both passes strictly exclude India.
     */
    public function shouldAcceptLocationForPass(string $location, int $pass): bool
    {
        $trimmed = trim($location);
        if ($trimmed === '') {
            return false;
        }

        // Never scrape jobs located in India.
        if ($this->isLocationInIndia($trimmed)) {
            return false;
        }

        $classification = $this->classifier()->classify($trimmed);
        $mode = $classification['work_mode'];

        if ($classification['remote_restriction'] === 'India') {
            return false;
        }

        if ($pass === 1) {
            return $mode === RemoteWorkClassifier::MODE_REMOTE_GLOBAL;
        }

        // Pass 2: outside India, non-global (remote-restricted outside India or onsite outside India).
        return $mode !== RemoteWorkClassifier::MODE_REMOTE_GLOBAL;
    }

    /**
     * Evaluates description-level remote/India and 0-3 yr experience rules.
     *
     * @return array{accept:bool, reason:?string, remote:array{work_mode:string,remote_restriction:?string}, experienceYears:?int}
     */
    public function evaluateDescriptionEligibility(string $location, string $contentHtml, int $pass): array
    {
        $remote = $this->classifier()->classify($location, $contentHtml);

        if ($remote['remote_restriction'] === 'India' || $this->isIndiaFocusedDescription($contentHtml)) {
            return ['accept' => false, 'reason' => 'restricted to or based in India', 'remote' => $remote, 'experienceYears' => null];
        }

        if ($pass === 1 && $remote['work_mode'] !== RemoteWorkClassifier::MODE_REMOTE_GLOBAL) {
            $region = $remote['remote_restriction'] ?? 'a specific region';
            return ['accept' => false, 'reason' => "remote but restricted to {$region}", 'remote' => $remote, 'experienceYears' => null];
        }

        $expAnalysis = $this->analyzeExperienceRequirement($contentHtml);
        if ($expAnalysis['reject']) {
            return ['accept' => false, 'reason' => $expAnalysis['reason'], 'remote' => $remote, 'experienceYears' => $expAnalysis['years']];
        }

        return [
            'accept'          => true,
            'reason'          => null,
            'remote'          => $remote,
            'experienceYears' => $expAnalysis['years'],
        ];
    }

    /**
     * Validates full job description details (remote eligibility, 0-3 yrs experience),
     * parses with AI, and persists a draft Job record.
     *
     * @return array{expCategory:string, workMode:string}|null
     */
    private function evaluateAndStoreJob(
        string $jobTitle,
        string $location,
        string $jobUrl,
        string $contentHtml,
        int $pass,
        GeminiParserService $parser
    ): ?array {
        if (empty(trim($contentHtml))) {
            return null;
        }

        $eligibility = $this->evaluateDescriptionEligibility($location, $contentHtml, $pass);
        if (!$eligibility['accept']) {
            $this->line("   -> Skipped: {$eligibility['reason']}.");
            return null;
        }

        $remote = $eligibility['remote'];
        $experienceYears = $eligibility['experienceYears'];

        $parsedFields = $parser->parseJobDescription($contentHtml, $jobTitle, $location);

        $this->line("   -> Sleeping 4s for API rate limits...");
        sleep(4);

        if ($parsedFields === null) {
            $this->warn("   -> AI parsing failed for: {$jobTitle}");
            return null;
        }

        $expCategory = $this->classifyExperienceLevel(strtolower($jobTitle), $parsedFields, $experienceYears);
        if ($expCategory === 'experienced') {
            $yrsDisplay = $experienceYears !== null ? "{$experienceYears}+" : 'classification-based';
            $this->line("   -> Skipped: Classified as 'experienced' ({$yrsDisplay}). Only intern/fresher/entry-level (0-{$this->maxYears} yrs) allowed.");
            return null;
        }

        $batchesField = $this->buildBatchesField($parsedFields, $expCategory, $experienceYears);
        $jobtypeId    = $this->getCompanyTypeId($parsedFields['companyType'] ?? null);
        $locationId   = $this->getLocationId($location, $remote['work_mode']);
        $expLevelId   = $this->getExpLevelId($expCategory, $experienceYears);
        $roleId       = $this->getRoleId($jobTitle);
        $provenance   = $this->verifier->classify($jobUrl);

        Jobs::create([
            'title'                     => $parsedFields['seoTitle'] ?? $jobTitle,
            'role'                      => $jobTitle,
            'location'                  => $location,
            'joblink'                   => $jobUrl,
            'description'               => $parsedFields['jobDescription'] ?? strip_tags($contentHtml),
            'rolesAndResponsibilities'  => $parsedFields['rolesAndResponsibilities'] ?? null,
            'requirements'              => $parsedFields['requirements'] ?? null,
            'niceToHave'                => $parsedFields['niceToHave'] ?? null,
            'eligibility'               => $parsedFields['eligibility'] ?? null,
            'pay'                       => $parsedFields['estimatedPayRange'] ?? null,
            'batches'                   => $batchesField,
            'status'                    => 'draft',
            'jobtype'                   => $jobtypeId,
            'jobbycity'                 => $locationId,
            'jobbyrole'                 => $roleId,
            'jobexplevel'               => $expLevelId,
            'ats_source'                => $provenance['ats_source'],
            'verification_tier'         => $provenance['verification_tier'],
            'experience_years_required' => $experienceYears,
            'is_fresher_friendly'       => $this->verifier->isFresherFriendly(
                $experienceYears,
                $expCategory
            ),
            'work_mode'                 => $remote['work_mode'],
            'remote_restriction'        => $remote['remote_restriction'],
        ]);

        return [
            'expCategory' => $expCategory,
            'workMode'    => $remote['work_mode'],
        ];
    }

    /**
     * Determines if a job title is an eligible technical/software OR technical support role.
     * Explicitly includes Technical Support Engineer, Technical Customer Support,
     * and related technical support roles while excluding purely non-technical functions.
     */
    public function isTechnicalSoftwareRole(string $title): bool
    {
        $title = strtolower($title);

        if ($this->isTechnicalSupportRole($title)) {
            return true;
        }

        // Exclude non-technical roles for general engineering/software branch
        $blacklistRegex = '/\b(helpdesk|help desk|customer|sales|marketing|hr|human resources|recruiter|recruiting|talent|operations|ops|designer|design|finance|accounting|accountant|legal|writer|content|admin|administrator|coordinator|executive|assistant|business analyst|product manager|product owner|consultant|strategist|compliance|media|copywriter|editor|purchasing|buyer|logistics|supply chain|growth|social media|pr|public relations|receptionist|clerk|secretary|payroll|billing)\b/i';
        if (preg_match($blacklistRegex, $title)) {
            return false;
        }

        // Include technical / software engineering role keywords
        $whitelistRegex = '/\b(support|software|developer|engineer|engineering|sde|swe|programmer|coder|frontend|front-end|backend|back-end|fullstack|full-stack|devops|cloud|qa|test|testing|sdet|data|analytics|machine learning|ml|ai|artificial intelligence|systems|network|security|cybersecurity|database|db|infrastructure|mobile|android|ios|sre|platform|site reliability|automation|embedded|firmware|hardware|computer science|cs|it|information technology)\b/i';
        return (bool) preg_match($whitelistRegex, $title);
    }

    /**
     * Matches technical support roles (Technical Support Engineer, Technical Customer Support,
     * Application/Cloud/IT/Software/Product Support, Helpdesk/Service Desk, etc.),
     * while excluding non-technical support functions like Sales/HR/Finance support.
     */
    public function isTechnicalSupportRole(string $title): bool
    {
        $title = strtolower($title);

        $nonTechSupportBlacklist = '/\b(sales|marketing|hr|human resources|recruiter|recruiting|talent|finance|accounting|accountant|legal|payroll|billing|admin|administrative|executive assistant|office|facilities|logistics|supply chain|procurement|purchasing|merchandising)\b/i';
        if (preg_match($nonTechSupportBlacklist, $title)) {
            return false;
        }

        $techSupportPatterns = [
            '/\b(?:technical|tech)\s+(?:customer\s+)?support\b/i',
            '/\bcustomer\s+technical\s+support\b/i',
            '/\btechnical\s+customer\s+(?:care|service|experience|operations|specialist|representative|associate)\b/i',
            '/\b(?:customer|client)\s+support\s+(?:engineer|developer|technician|specialist\s*-\s*technical)\b/i',
            '/\bsupport\s+(?:engineer|developer|technician)\b/i',
            '/\b(?:application|app|software|cloud|platform|saas|api|developer|solutions?|systems?|network|infrastructure|desktop|it|production|l1|l2|tier\s*[12])\s+(?:technical\s+)?support\b/i',
            '/\b(?:technical\s+)?(?:help\s*desk|helpdesk|service\s*desk)\b/i',
        ];

        foreach ($techSupportPatterns as $pattern) {
            if (preg_match($pattern, $title)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Rejects senior, staff, leadership, or high-level titles early before fetching details.
     */
    public function isSeniorTitle(string $title): bool
    {
        return (bool) preg_match(
            '/\b(?:senior|staff|principal|lead|manager|director|vp|avp|head\s+of|architect|distinguished|fellow|chief|mid-?senior)\b|\bsr\b\.?|\b(?:iii|iv|v|l[4-7]|level\s*[3-9]|tier\s*[3-9])\b/i',
            $title
        );
    }

    /**
     * Splits a run's quota between globally-remote and outside-India non-global roles.
     *
     * @return array{0:int,1:int} [remoteQuota, outsideIndiaQuota]
     */
    public function splitQuota(int $max, bool $remoteOnly, ?float $remoteShare = null): array
    {
        if ($max <= 0) {
            return [0, 0];
        }

        if ($remoteOnly) {
            return [$max, 0];
        }

        $share = $remoteShare ?? ($this->input ? (float) $this->option('remote-share') : 0.85);
        $share = min(1.0, max(0.0, $share));

        if ($share >= 1.0) {
            return [$max, 0];
        }

        if ($share <= 0.0) {
            return [0, $max];
        }

        $remote = (int) round($max * $share);

        // When $max > 1, ensure remote gets the majority and neither side starves silently.
        if ($max === 1) {
            return [1, 0];
        }

        $remote = max(1, min($max - 1, $remote));

        return [$remote, $max - $remote];
    }

    /**
     * Checks if a location string refers to India.
     */
    public function isLocationInIndia(string $location): bool
    {
        $location = strtolower($location);
        $indiaKeywords = [
            'india', 'bharat', 'bangalore', 'bengaluru', 'hyderabad', 'pune', 'mumbai',
            'navi mumbai', 'thane', 'delhi', 'new delhi', 'ncr', 'noida', 'gurugram',
            'gurgaon', 'chennai', 'kolkata', 'ahmedabad', 'thiruvananthapuram', 'trivandrum',
            'kochi', 'indore', 'chandigarh', 'mohali', 'jaipur', 'lucknow', 'coimbatore',
            'nagpur', 'visakhapatnam', 'vizag', 'bhubaneswar', 'mangalore', 'mysore', 'mysuru',
            'surat', 'vadodara', 'karnataka', 'maharashtra', 'telangana', 'tamil nadu', 'kerala',
        ];

        foreach ($indiaKeywords as $keyword) {
            if (preg_match('/\b' . preg_quote($keyword, '/') . '\b/i', $location)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Checks if the description body ties the role specifically to India.
     */
    private function isIndiaFocusedDescription(string $contentHtml): bool
    {
        $text = strtolower(strip_tags($contentHtml));
        return (bool) preg_match(
            '/\b(?:based in india|located in india|work from our (?:bengaluru|bangalore|hyderabad|pune|mumbai|delhi|noida|gurgaon|gurugram|chennai) office|india only|residents of india|indian citizens)\b/i',
            $text
        );
    }

    /**
     * Evaluates whether the JD's experience requirements fit within 0-{$this->maxYears} years.
     * Explicitly rejects 3+ / minimum 3+ open-ended demands and ranges above the ceiling,
     * while allowing 0-3, 1-3, 0-2, 1-2, 0-1, 0+, 1+, 2+, internships, and freshers.
     *
     * @return array{years:?int, reject:bool, reason:?string}
     */
    public function analyzeExperienceRequirement(string $contentHtml): array
    {
        $text = mb_strtolower(strip_tags(html_entity_decode($contentHtml, ENT_QUOTES | ENT_HTML5, 'UTF-8')), 'UTF-8');
        $maxYears = null;

        // 1. Range format: "X-Y years", "X–Y years", "X to Y years"
        if (preg_match_all('/(\d+)\s*(?:-|–|—|to)\s*(\d+)\s*(\+)?\s*(?:years?|yrs?)\b/iu', $text, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $lower   = (int) $m[1];
                $upper   = (int) $m[2];
                $hasPlus = !empty($m[3]);

                if ($upper > 25 || $lower > $upper) {
                    continue;
                }

                if ($maxYears === null || $upper > $maxYears) {
                    $maxYears = $upper;
                }

                if ($upper > $this->maxYears) {
                    return ['years' => $maxYears, 'reject' => true, 'reason' => "demands {$lower}-{$upper} yrs (ceiling {$this->maxYears})"];
                }

                if ($hasPlus && $upper >= $this->maxYears && $this->maxYears > 0) {
                    return ['years' => $maxYears, 'reject' => true, 'reason' => "demands {$lower}-{$upper}+ yrs (exceeds 0-{$this->maxYears} range)"];
                }
            }
        }

        // 2. Experience prefix: "experience: X-Y years", "experience of X+ years"
        if (preg_match_all('/(?:experience|exp\.?)[\s:]*(?:of\s*)?(\d+)\s*(\+)?\s*(?:(?:-|–|—|to)\s*(\d+)\s*(\+)?)?\s*(?:years?|yrs?)\b/iu', $text, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $first      = (int) $m[1];
                $firstPlus  = !empty($m[2]);
                $second     = isset($m[3]) && $m[3] !== '' ? (int) $m[3] : null;
                $secondPlus = !empty($m[4]);

                $upper   = $second !== null ? $second : $first;
                $hasPlus = $second !== null ? $secondPlus : $firstPlus;

                if ($upper > 25) {
                    continue;
                }

                if ($maxYears === null || $upper > $maxYears) {
                    $maxYears = $upper;
                }

                if ($upper > $this->maxYears) {
                    return ['years' => $maxYears, 'reject' => true, 'reason' => "demands {$upper} yrs (ceiling {$this->maxYears})"];
                }

                if ($hasPlus && $upper >= $this->maxYears && $this->maxYears > 0) {
                    return ['years' => $maxYears, 'reject' => true, 'reason' => "demands {$upper}+ yrs (exceeds 0-{$this->maxYears} range)"];
                }
            }
        }

        // 3. Single number + experience / domain context: "3+ years of experience", "4+ years in technical support"
        $singlePatterns = [
            '/\b(\d+)\s*(\+)?\s*(?:years?|yrs?)(?:\s*[\'’])?\s+(?:of\s+)?(?:relevant\s+|related\s+|professional\s+|practical\s+|industry\s+|work\s+|hands[- ]on\s+|direct\s+|technical\s+|customer\s+support\s+|software\s+|engineering\s+|support\s+)?(?:experience|background)\b/iu',
            '/\b(\d+)\s*(\+)?\s*(?:years?|yrs?)\s+(?:working\s+(?:with|in|on)|building|developing|supporting|troubleshooting|managing|in\s+(?:software|tech|technical|support|customer\s+support|engineering|it|qa|devops|cloud|data))\b/iu',
        ];

        foreach ($singlePatterns as $pattern) {
            if (preg_match_all($pattern, $text, $matches, PREG_SET_ORDER)) {
                foreach ($matches as $m) {
                    $yrs     = (int) $m[1];
                    $hasPlus = !empty($m[2]);

                    if ($yrs > 25) {
                        continue;
                    }

                    if ($maxYears === null || $yrs > $maxYears) {
                        $maxYears = $yrs;
                    }

                    if ($yrs > $this->maxYears) {
                        return ['years' => $maxYears, 'reject' => true, 'reason' => "demands {$yrs} yrs (ceiling {$this->maxYears})"];
                    }

                    if ($hasPlus && $yrs >= $this->maxYears && $this->maxYears > 0) {
                        return ['years' => $maxYears, 'reject' => true, 'reason' => "demands {$yrs}+ yrs (exceeds 0-{$this->maxYears} range)"];
                    }
                }
            }
        }

        // 4. Minimum / at least X years
        if (preg_match_all('/(?:minimum|at\s+least|min\.?)\s*(?:of\s+)?(\d+)\s*(\+)?\s*(?:years?|yrs?)\b/iu', $text, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $yrs = (int) $m[1];
                if ($yrs > 25) {
                    continue;
                }

                if ($maxYears === null || $yrs > $maxYears) {
                    $maxYears = $yrs;
                }

                if ($yrs > $this->maxYears || ($yrs >= $this->maxYears && $this->maxYears > 0)) {
                    return ['years' => $maxYears, 'reject' => true, 'reason' => "demands minimum {$yrs} yrs (exceeds 0-{$this->maxYears} range)"];
                }
            }
        }

        // 5. Seniority phrases when no explicit 0-3 year allowance was stated
        if ($maxYears === null) {
            $seniorPhrases = [
                'extensive experience',
                'seasoned professional',
                'deep expertise',
                'significant experience',
                'substantial experience',
            ];
            foreach ($seniorPhrases as $phrase) {
                if (str_contains($text, $phrase)) {
                    return ['years' => null, 'reject' => true, 'reason' => "senior phrasing '{$phrase}'"];
                }
            }
        }

        return ['years' => $maxYears, 'reject' => false, 'reason' => null];
    }

    /**
     * Classifies the experience level: intern, fresher, entry-level, or experienced.
     */
    public function classifyExperienceLevel(string $title, array $parsedFields, ?int $experienceYears): string
    {
        $title = strtolower($title);

        if (Str::contains($title, ['intern', 'internship', 'co-op', 'coop'])) {
            return 'intern';
        }
        if (Str::contains($title, ['fresher', 'trainee', 'apprentice', 'new grad', 'graduate', 'entry level', 'entry-level', 'junior', 'jr.'])) {
            return 'fresher';
        }

        if ($this->isSeniorTitle($title)) {
            return 'experienced';
        }

        if ($experienceYears !== null) {
            if ($experienceYears <= 1) {
                return 'fresher';
            }
            if ($experienceYears <= $this->maxYears) {
                return 'entry-level';
            }
            return 'experienced';
        }

        if (isset($parsedFields['jobRoleCategory'])) {
            $cat = strtolower($parsedFields['jobRoleCategory']);
            if (str_contains($cat, 'intern')) return 'intern';
            if (str_contains($cat, 'fresher')) return 'fresher';
            if (str_contains($cat, 'entry')) return 'entry-level';
            if (str_contains($cat, 'mid')) return 'entry-level';
            if (str_contains($cat, 'experienced')) return 'experienced';
        }

        return 'fresher';
    }

    /**
     * Builds the batches field: includes passout batches + experience requirement.
     */
    private function buildBatchesField(array $parsedFields, string $expCategory, ?int $experienceYears): string
    {
        $parts = [];

        if (!empty($parsedFields['eligibleBatches'])) {
            $parts[] = $parsedFields['eligibleBatches'];
        }

        if ($expCategory === 'intern') {
            $parts[] = 'Internship (No experience required)';
        } elseif ($expCategory === 'fresher') {
            $parts[] = $experienceYears === 1 ? '0-1 years experience' : '0-1 years / Freshers';
        } elseif ($expCategory === 'entry-level' || $expCategory === 'mid-level') {
            $yrs = min($this->maxYears, $experienceYears ?? $this->maxYears);
            $parts[] = "0-{$yrs} years experience";
        } elseif ($expCategory === 'experienced') {
            $yrs = $experienceYears ?? ($this->maxYears + 1);
            $parts[] = "{$yrs}+ years experience required";
        }

        return implode(' | ', $parts) ?: '2024, 2025, 2026 passout';
    }

    /**
     * Maps location & work mode to LocationCat ID (Remote or OutSide IN for global/outside-India jobs).
     */
    private function getLocationId(string $location, string $workMode = RemoteWorkClassifier::MODE_ONSITE): int
    {
        if ($workMode === RemoteWorkClassifier::MODE_REMOTE_GLOBAL) {
            return $this->lookupLocationCatId('Remote', 4);
        }

        $loc = strtolower($location);
        if (str_contains($loc, 'bengaluru') || str_contains($loc, 'bangalore')) return 1;
        if (str_contains($loc, 'noida') || str_contains($loc, 'delhi') || str_contains($loc, 'new delhi')) return 2;
        if (str_contains($loc, 'gurgaon') || str_contains($loc, 'gurugram') || str_contains($loc, 'haryana')) return 3;
        if (str_contains($loc, 'hyderabad') || str_contains($loc, 'secunderabad')) return 5;
        if (str_contains($loc, 'chennai') || str_contains($loc, 'madras')) return 6;
        if (str_contains($loc, 'pune')) return 7;
        if (str_contains($loc, 'mumbai') || str_contains($loc, 'bombay') || str_contains($loc, 'navi mumbai')) return 8;

        if ($this->classifier()->isRemote($workMode)) {
            return $this->lookupLocationCatId('OutSide IN', $this->lookupLocationCatId('Remote', 4));
        }

        return $this->lookupLocationCatId('OutSide IN', $this->lookupLocationCatId('Remote', 4));
    }

    private function lookupLocationCatId(string $name, int $fallback): int
    {
        if (array_key_exists($name, $this->locationIdCache)) {
            return $this->locationIdCache[$name];
        }

        try {
            $id = \App\Models\LocationCat::where('name', $name)->value('id');
            $resolved = $id ? (int) $id : $fallback;
        } catch (\Throwable $e) {
            $resolved = $fallback;
        }

        return $this->locationIdCache[$name] = $resolved;
    }

    /**
     * Maps a job title to the matching Roles category ID if present in DB.
     */
    private function getRoleId(string $title): ?int
    {
        $roleName = $this->resolveRoleCategoryName($title);
        if ($roleName === null) {
            return null;
        }

        if (array_key_exists($roleName, $this->roleIdCache)) {
            return $this->roleIdCache[$roleName];
        }

        try {
            $id = \App\Models\Roles::where('name', $roleName)->value('id');
            $resolved = $id ? (int) $id : null;
        } catch (\Throwable $e) {
            $resolved = null;
        }

        return $this->roleIdCache[$roleName] = $resolved;
    }

    private function resolveRoleCategoryName(string $title): ?string
    {
        if ($this->isTechnicalSupportRole($title)) {
            return 'Technical Support Engineer';
        }

        $t = strtolower($title);
        if (preg_match('/\b(fullstack|full-stack|full stack)\b/', $t)) return 'Full Stack Developer';
        if (preg_match('/\b(frontend|front-end|front end)\b/', $t)) return 'Frontend Developer';
        if (preg_match('/\b(backend|back-end|back end)\b/', $t)) return 'Backend Developer';
        if (preg_match('/\b(devops|sre|site reliability)\b/', $t)) return 'DevOps Engineer';
        if (preg_match('/\b(qa|sdet|test|testing|quality assurance)\b/', $t)) return 'QA/Automation Tester';
        if (preg_match('/\b(machine learning|ml|ai|artificial intelligence)\b/', $t)) return 'Machine Learning Engineer';
        if (preg_match('/\b(data scientist)\b/', $t)) return 'Data Scientist';
        if (preg_match('/\b(data analyst|analytics)\b/', $t)) return 'Data Analyst';
        if (preg_match('/\b(cloud)\b/', $t)) return 'Cloud Engineer';
        if (preg_match('/\b(cybersecurity|security)\b/', $t)) return 'Cybersecurity Analyst';
        if (preg_match('/\b(software|developer|engineer|sde|swe|programmer|mobile|android|ios)\b/', $t)) return 'Software Developer/Engineer';

        return null;
    }

    /**
     * Maps experience category and years to ExpLevelCat ID.
     */
    public function getExpLevelId(string $expCategory, ?int $years = null): int
    {
        if ($expCategory === 'intern') return 1; // Internships
        if ($expCategory === 'fresher') {
            if ($years === 1) return 3; // 0-1 Years
            return 2; // Freshers
        }
        if ($expCategory === 'entry-level' || $expCategory === 'mid-level') {
            if ($years === null || $years <= 3) return 4; // 1-3 Years
            return 5; // 3-5 Years
        }
        if ($expCategory === 'experienced') {
            return 6; // Senior Roles (5+ Years)
        }
        return 2; // Default to Freshers
    }

    /**
     * Maps the companyType string from Groq to the corresponding integer ID in jobsbcompanytype table.
     */
    private function getCompanyTypeId(?string $companyType): int
    {
        if (!$companyType) return 1;
        
        $type = strtolower($companyType);
        if (str_contains($type, 'product')) return 1;
        if (str_contains($type, 'service')) return 2;
        if (str_contains($type, 'startup')) return 3;
        if (str_contains($type, 'mnc')) return 4;
        if (str_contains($type, 'remote')) return 5;

        return 1;
    }
}
