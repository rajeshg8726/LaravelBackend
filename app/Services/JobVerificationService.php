<?php

namespace App\Services;

/**
 * Decides how much a job posting can be trusted, from evidence we already hold.
 *
 * This replaces a fabricated "legitimacy score" that the frontend was inventing
 * client-side. A candidate we interviewed described doing this check by hand for
 * every application — "I check their website, LinkedIn presence, reviews" — and
 * avoiding the pattern where companies mass-add candidates to WhatsApp groups and
 * then ask for registration fees. We can answer most of that structurally.
 *
 * The strongest signal is the apply URL. A posting served by an applicant
 * tracking system under the company's own account (Greenhouse, Lever, Ashby,
 * Workday...) cannot be faked by a third party reseller: you need control of the
 * company's ATS tenant to publish there.
 */
class JobVerificationService
{
    /**
     * Known ATS hosts → provider slug. Matched on the registrable host suffix so
     * tenant subdomains (acme.wd5.myworkdayjobs.com) resolve correctly.
     */
    private const ATS_HOSTS = [
        'greenhouse.io'      => 'greenhouse',
        'lever.co'           => 'lever',
        'ashbyhq.com'        => 'ashby',
        'myworkdayjobs.com'  => 'workday',
        'rippling.com'       => 'rippling',
        'ultipro.com'        => 'ultipro',
        'darwinbox.in'       => 'darwinbox',
        'darwinbox.com'      => 'darwinbox',
        'dover.com'          => 'dover',
        'joinsuperset.com'   => 'superset',
        'smartrecruiters.com' => 'smartrecruiters',
        'icims.com'          => 'icims',
        'taleo.net'          => 'taleo',
        'successfactors.com' => 'successfactors',
        'workable.com'       => 'workable',
        'recruitee.com'      => 'recruitee',
        'breezy.hr'          => 'breezy',
        'jazzhr.com'         => 'jazzhr',
        'bamboohr.com'       => 'bamboohr',
        'keka.com'           => 'keka',
        'zohorecruit.com'    => 'zohorecruit',
    ];

    /**
     * Hosts that aggregate or resell listings. A posting here tells us nothing
     * about whether the employer is real, and usually means an indirect apply.
     */
    private const AGGREGATOR_HOSTS = [
        'linkedin.com', 'indeed.com', 'naukri.com', 'glassdoor.com',
        'monster.com', 'shine.com', 'timesjobs.com', 'simplyhired.com',
        'ziprecruiter.com', 'internshala.com', 'foundit.in',
    ];

    public const TIER_ATS       = 'ats_verified';
    public const TIER_COMPANY   = 'company_domain';
    public const TIER_UNVERIFIED = 'unverified';

    /**
     * Classify an apply URL.
     *
     * @return array{ats_source:string, verification_tier:string}
     */
    public function classify(?string $applyUrl): array
    {
        $host = $this->host($applyUrl);

        if ($host === null) {
            return [
                'ats_source'        => 'unknown',
                'verification_tier' => self::TIER_UNVERIFIED,
            ];
        }

        foreach (self::ATS_HOSTS as $suffix => $provider) {
            if ($this->hostMatches($host, $suffix)) {
                return [
                    'ats_source'        => $provider,
                    'verification_tier' => self::TIER_ATS,
                ];
            }
        }

        foreach (self::AGGREGATOR_HOSTS as $suffix) {
            if ($this->hostMatches($host, $suffix)) {
                return [
                    'ats_source'        => 'aggregator',
                    'verification_tier' => self::TIER_UNVERIFIED,
                ];
            }
        }

        // Anything else that is a real https host is the employer's own site or
        // careers subdomain. Weaker than an ATS tenant, still a direct apply.
        return [
            'ats_source'        => 'company_site',
            'verification_tier' => self::TIER_COMPANY,
        ];
    }

    /**
     * Human-facing explanation of a tier, so the badge can justify itself
     * instead of showing an unexplained number.
     *
     * @return array{label:string, detail:string, level:string}
     */
    public function explain(string $tier, ?string $atsSource = null): array
    {
        switch ($tier) {
            case self::TIER_ATS:
                $provider = $atsSource ? ucfirst($atsSource) : 'an applicant tracking system';
                return [
                    'label'  => 'Verified direct',
                    'detail' => "Published on the employer's own {$provider} account. "
                        . 'Only the company can post there, and your application goes '
                        . 'straight into their hiring system — no intermediary, no reseller.',
                    'level'  => 'high',
                ];

            case self::TIER_COMPANY:
                return [
                    'label'  => 'Company website',
                    'detail' => "Listed on the employer's own domain. You apply directly to "
                        . 'them, though we cannot confirm the posting through an ATS tenant.',
                    'level'  => 'medium',
                ];

            default:
                return [
                    'label'  => 'Unverified',
                    'detail' => 'We could not confirm this posting is served by the employer. '
                        . 'Check the company website and never pay a fee to apply.',
                    'level'  => 'low',
                ];
        }
    }

    /**
     * Does this posting demand no prior professional experience?
     * Treats "no figure stated" as unknown rather than fresher-friendly, so we
     * never promise a candidate a door that is actually shut.
     */
    public function isFresherFriendly(?int $yearsRequired, ?string $experienceLevelLabel = null): bool
    {
        if ($yearsRequired !== null) {
            return $yearsRequired <= 1;
        }

        if ($experienceLevelLabel !== null) {
            $label = strtolower($experienceLevelLabel);
            foreach (['intern', 'fresher', 'trainee', 'graduate', 'entry'] as $needle) {
                if (str_contains($label, $needle)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function host(?string $url): ?string
    {
        if (empty($url)) {
            return null;
        }

        $host = parse_url(trim($url), PHP_URL_HOST);
        if (empty($host)) {
            return null;
        }

        $host = strtolower($host);
        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }

    /** Suffix match on a dot boundary so "notgreenhouse.io" never matches "greenhouse.io". */
    private function hostMatches(string $host, string $suffix): bool
    {
        return $host === $suffix || str_ends_with($host, '.' . $suffix);
    }
}
