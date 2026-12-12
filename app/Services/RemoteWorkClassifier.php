<?php

namespace App\Services;

/**
 * Decides whether a posting is actually open to someone applying from anywhere.
 *
 * "Remote" on a job board is not one thing. A posting labelled "Remote" is
 * frequently "Remote — United States", enforced by a work-authorization clause
 * buried in the description. Sending a candidate in India to apply for that
 * wastes their time, which is the single complaint our user research surfaced
 * most often.
 *
 * So we classify three ways:
 *
 *   remote_global     — remote with no geographic restriction we can find
 *   remote_restricted — remote, but locked to a country or region (we record which)
 *   onsite            — tied to a physical location
 *
 * The restriction is stored alongside the verdict so the UI can say
 * "Remote (US only)" rather than leaving the candidate to discover it after
 * writing a cover letter.
 */
class RemoteWorkClassifier
{
    public const MODE_REMOTE_GLOBAL     = 'remote_global';
    public const MODE_REMOTE_RESTRICTED = 'remote_restricted';
    public const MODE_ONSITE            = 'onsite';

    /** Phrases in a location field that mean the role is not tied to an office. */
    private const REMOTE_MARKERS = [
        'remote', 'anywhere', 'work from home', 'wfh', 'telecommute',
        'home based', 'home-based', 'virtual',
    ];

    /**
     * Phrases that look remote but are not. "Remote-Friendly (Travel-Required)"
     * alongside a list of offices is a hybrid role tied to those offices — a
     * candidate abroad cannot take it, and treating it as remote sends them to
     * a guaranteed rejection.
     */
    private const HYBRID_MARKERS = [
        'remote-friendly', 'remote friendly', 'hybrid', 'travel-required',
        'travel required', 'in-office', 'in office', 'partially remote',
        'remote optional', 'flexible/hybrid', 'occasional travel',
    ];

    /**
     * US state abbreviations. A location naming these is anchored to the US
     * even when it never spells out "United States" — the case that slipped
     * through on "San Francisco, CA | Seattle, WA | New York City, NY".
     */
    private const US_STATE_CODES = [
        'al','ak','az','ar','ca','co','ct','de','fl','ga','hi','id','il','in',
        'ia','ks','ky','la','me','md','ma','mi','mn','ms','mo','mt','ne','nv',
        'nh','nj','nm','ny','nc','nd','oh','ok','or','pa','ri','sc','sd','tn',
        'tx','ut','vt','va','wa','wv','wi','wy','dc',
    ];

    /** Phrases that explicitly mean "no geographic restriction". */
    private const GLOBAL_MARKERS = [
        'worldwide', 'anywhere in the world', 'globally remote', 'remote - global',
        'remote (global)', 'anywhere', 'any location', 'fully remote - worldwide',
    ];

    /**
     * Region restrictions, checked against BOTH the location string and the
     * description. Ordered so more specific regions win over bare country names.
     */
    private const REGION_PATTERNS = [
        'United States' => '/\b(?:u\.?s\.?a?|united states|usa only|us only|us-based|us based|stateside)\b/i',
        'Canada'        => '/\bcanada(?:\s+only)?\b|\bcanadian\b/i',
        'United Kingdom'=> '/\b(?:u\.?k\.?|united kingdom|england|scotland|wales)\b/i',
        'European Union'=> '/\b(?:eu only|european union|eea|emea)\b/i',
        'Europe'        => '/\beurope(?:an)?\b/i',
        'India'         => '/\bindia(?:\s+only)?\b/i',
        'Australia'     => '/\baustralia(?:\s+only)?\b|\banz\b/i',
        'Singapore'     => '/\bsingapore\b/i',
        'Germany'       => '/\bgermany\b|\bdeutschland\b/i',
        'LATAM'         => '/\blatam\b|\blatin america\b/i',
        'APAC'          => '/\bapac\b|\basia[- ]pacific\b/i',
    ];

    /**
     * Work-authorization language. This is the clause that most often turns an
     * apparently open "Remote" role into a closed one, and it lives in the
     * description rather than the location field.
     */
    private const AUTHORIZATION_PATTERNS = [
        'United States'  => '/\b(?:authori[sz]ed to work in the (?:us|u\.s\.|united states)|us work authori[sz]ation|must be located in the (?:us|united states)|eligible to work in the (?:us|united states)|green card|h1-?b)\b/i',
        'United Kingdom' => '/\b(?:right to work in the uk|uk work authori[sz]ation|must be based in the uk)\b/i',
        'Canada'         => '/\b(?:authori[sz]ed to work in canada|must be located in canada)\b/i',
        'European Union' => '/\b(?:right to work in the eu|eu work authori[sz]ation|must be based in the eu)\b/i',
        'India'          => '/\b(?:must be (?:located|based) in india|authori[sz]ed to work in india)\b/i',
    ];

    /**
     * @return array{work_mode:string, remote_restriction:?string}
     */
    public function classify(?string $location, ?string $description = null): array
    {
        $loc  = strtolower(trim((string) $location));
        $desc = strtolower(strip_tags((string) $description));

        // An empty location tells us nothing. Previously this was treated as
        // remote, which quietly mislabelled every posting with a missing field.
        if ($loc === '') {
            return $this->result(self::MODE_ONSITE, null);
        }

        if (!$this->looksRemote($loc)) {
            return $this->result(self::MODE_ONSITE, null);
        }

        // Explicitly worldwide beats everything else.
        foreach (self::GLOBAL_MARKERS as $marker) {
            if (str_contains($loc, $marker)) {
                return $this->result(self::MODE_REMOTE_GLOBAL, null);
            }
        }

        // "Remote-friendly"/"hybrid" means office-anchored, not location-free.
        foreach (self::HYBRID_MARKERS as $marker) {
            if (str_contains($loc, $marker)) {
                return $this->result(self::MODE_ONSITE, null);
            }
        }

        // A region named in the location field, e.g. "Remote - United States".
        // Strip the remote words first so "Remote" itself cannot match a region.
        $locWithoutRemoteWords = $this->stripRemoteWords($loc);
        foreach (self::REGION_PATTERNS as $region => $pattern) {
            if ($locWithoutRemoteWords !== '' && preg_match($pattern, $locWithoutRemoteWords)) {
                return $this->result(self::MODE_REMOTE_RESTRICTED, $region);
            }
        }

        // A US state code anchors the role to the US even with no country named.
        if ($this->mentionsUsState($locWithoutRemoteWords)) {
            return $this->result(self::MODE_REMOTE_RESTRICTED, 'United States');
        }

        /*
         * Anything else left over is a named place, e.g. "Remote | Berlin".
         * We cannot say which country without a gazetteer, but we can say it is
         * not unrestricted — which is the decision that matters. Reporting it as
         * region-restricted with no named region is more honest than promising
         * a candidate abroad that they can apply.
         */
        if ($this->looksLikeNamedPlace($locWithoutRemoteWords)) {
            return $this->result(self::MODE_REMOTE_RESTRICTED, null);
        }

        // Nothing in the location field — check the description for the
        // work-authorization clause that closes the role in practice.
        if ($desc !== '') {
            foreach (self::AUTHORIZATION_PATTERNS as $region => $pattern) {
                if (preg_match($pattern, $desc)) {
                    return $this->result(self::MODE_REMOTE_RESTRICTED, $region);
                }
            }
        }

        // Remote, and we found nothing restricting it.
        return $this->result(self::MODE_REMOTE_GLOBAL, null);
    }

    public function isRemote(string $mode): bool
    {
        return $mode === self::MODE_REMOTE_GLOBAL || $mode === self::MODE_REMOTE_RESTRICTED;
    }

    /** Human-facing label, so a listing never shows a bare enum. */
    public function label(string $mode, ?string $restriction = null): string
    {
        return match ($mode) {
            self::MODE_REMOTE_GLOBAL     => 'Remote — apply from anywhere',
            self::MODE_REMOTE_RESTRICTED => $restriction
                ? "Remote — {$restriction} only"
                : 'Remote — region restricted',
            default                      => 'On-site / hybrid',
        };
    }

    private function mentionsUsState(string $text): bool
    {
        if ($text === '') {
            return false;
        }

        foreach (self::US_STATE_CODES as $code) {
            // Two-letter codes are matched on word boundaries only, so "in"
            // inside "india" or "or" inside "sponsor" cannot trigger.
            if (preg_match('/(?<![a-z])' . $code . '(?![a-z])/i', $text)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether what remains after removing remote vocabulary still names a place.
     * Filler words are ignored so "remote - flexible hours" is not mistaken for
     * a geography.
     */
    private function looksLikeNamedPlace(string $text): bool
    {
        if ($text === '') {
            return false;
        }

        $filler = [
            'friendly', 'travel', 'required', 'optional', 'first', 'only', 'or',
            'and', 'the', 'full', 'time', 'part', 'contract', 'hours', 'flexible',
            'position', 'role', 'team', 'based', 'work', 'from', 'home', 'office',
        ];

        foreach (preg_split('/\s+/', $text) as $word) {
            $word = trim($word);
            if (strlen($word) < 3 || in_array($word, $filler, true)) {
                continue;
            }
            // A surviving alphabetic token is almost always a city or country.
            if (preg_match('/^[a-z]+$/i', $word)) {
                return true;
            }
        }

        return false;
    }

    private function looksRemote(string $location): bool
    {
        foreach (self::REMOTE_MARKERS as $marker) {
            if (str_contains($location, $marker)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Removes the remote vocabulary so what remains is the geography, if any.
     * "remote - united states" becomes "- united states"; plain "remote"
     * becomes empty, which correctly yields no region match.
     */
    private function stripRemoteWords(string $location): string
    {
        $cleaned = $location;
        foreach (self::REMOTE_MARKERS as $marker) {
            $cleaned = str_replace($marker, ' ', $cleaned);
        }
        // Drop separators and filler so a bare "remote, " does not look like data.
        $cleaned = preg_replace('/[^a-z0-9\s.]/i', ' ', $cleaned);
        return trim(preg_replace('/\s+/', ' ', $cleaned));
    }

    /** @return array{work_mode:string, remote_restriction:?string} */
    private function result(string $mode, ?string $restriction): array
    {
        return ['work_mode' => $mode, 'remote_restriction' => $restriction];
    }
}
