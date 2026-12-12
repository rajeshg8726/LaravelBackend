<?php

namespace Tests\Unit;

use App\Console\Commands\ScrapeAtsJobs;
use PHPUnit\Framework\TestCase;

class ScrapeAtsJobsConditionsTest extends TestCase
{
    private ScrapeAtsJobs $scraper;

    protected function setUp(): void
    {
        parent::setUp();
        $this->scraper = new ScrapeAtsJobs();
    }

    public function test_excludes_india_locations_in_both_passes(): void
    {
        $indiaLocations = [
            'India',
            'Bengaluru, India',
            'Bangalore',
            'Hyderabad, Telangana',
            'Remote - India',
            'Pune, Maharashtra',
            'Noida / Gurugram',
            'Mumbai',
            '',
        ];

        foreach ($indiaLocations as $loc) {
            $this->assertFalse($this->scraper->shouldAcceptLocationForPass($loc, 1), "Pass 1 should reject '{$loc}'");
            $this->assertFalse($this->scraper->shouldAcceptLocationForPass($loc, 2), "Pass 2 should reject '{$loc}'");
        }
    }

    public function test_accepts_remote_global_in_pass_1_and_outside_india_in_pass_2(): void
    {
        $this->assertTrue($this->scraper->shouldAcceptLocationForPass('Remote', 1));
        $this->assertTrue($this->scraper->shouldAcceptLocationForPass('Remote - Worldwide', 1));
        $this->assertTrue($this->scraper->shouldAcceptLocationForPass('Anywhere', 1));

        $this->assertFalse($this->scraper->shouldAcceptLocationForPass('Remote - United States', 1));
        $this->assertFalse($this->scraper->shouldAcceptLocationForPass('London, UK', 1));

        // Pass 2 accepts non-India locations that aren't global remote
        $this->assertTrue($this->scraper->shouldAcceptLocationForPass('Remote - United States', 2));
        $this->assertTrue($this->scraper->shouldAcceptLocationForPass('London, United Kingdom', 2));
        $this->assertTrue($this->scraper->shouldAcceptLocationForPass('Berlin, Germany', 2));
        $this->assertTrue($this->scraper->shouldAcceptLocationForPass('Toronto, Canada', 2));
        $this->assertFalse($this->scraper->shouldAcceptLocationForPass('Remote', 2));
    }

    public function test_description_eligibility_blocks_india_and_restricted_remote_in_pass_1(): void
    {
        $indiaBody = '<p>Remote role, must be located in India and work from our Bengaluru office.</p>';
        $resIndia = $this->scraper->evaluateDescriptionEligibility('Remote', $indiaBody, 1);
        $this->assertFalse($resIndia['accept']);

        $resIndiaPass2 = $this->scraper->evaluateDescriptionEligibility('Remote - APAC', $indiaBody, 2);
        $this->assertFalse($resIndiaPass2['accept']);

        $usAuthBody = '<p>Applicants must be authorized to work in the United States. 1-2 years of experience.</p>';
        $resUsPass1 = $this->scraper->evaluateDescriptionEligibility('Remote', $usAuthBody, 1);
        $this->assertFalse($resUsPass1['accept']);

        $resUsPass2 = $this->scraper->evaluateDescriptionEligibility('Remote - United States', $usAuthBody, 2);
        $this->assertTrue($resUsPass2['accept']);
    }

    public function test_quota_favors_remote_only_and_supports_full_remote_mode(): void
    {
        $this->assertSame([5, 1], $this->scraper->splitQuota(6, false, 0.85));
        $this->assertSame([9, 1], $this->scraper->splitQuota(10, false, 0.85));
        $this->assertSame([6, 0], $this->scraper->splitQuota(6, true));
        $this->assertSame([1, 0], $this->scraper->splitQuota(1, false, 0.85));
    }

    public function test_experience_allows_0_to_3_years_and_rejects_3_plus_or_4_plus(): void
    {
        $allowedDescriptions = [
            '0-3 years of relevant experience in technical support',
            '1-3 years of experience troubleshooting SaaS applications',
            '1–3 years experience in software engineering',
            '2-3 years of experience',
            '0-2 years experience required',
            '1+ years of experience with SQL and APIs',
            '2+ years of hands-on experience in customer support',
            'No prior experience required. Great for freshers and interns.',
            'Founded 20+ years ago, our company seeks an entry-level support engineer.',
        ];

        foreach ($allowedDescriptions as $desc) {
            $analysis = $this->scraper->analyzeExperienceRequirement($desc);
            $this->assertFalse($analysis['reject'], "Should allow: {$desc} (got: {$analysis['reason']})");
        }

        $rejectedDescriptions = [
            '3+ years of experience in technical support',
            'Minimum 3 years of relevant experience',
            'At least 3 years experience in SaaS support',
            '3-5 years of software engineering experience',
            '2-5 years experience required',
            '4+ years of experience in customer support',
            '5 years of professional experience',
            '4+ years working with cloud infrastructure',
            'We are looking for a seasoned professional with extensive experience.',
        ];

        foreach ($rejectedDescriptions as $desc) {
            $analysis = $this->scraper->analyzeExperienceRequirement($desc);
            $this->assertTrue($analysis['reject'], "Should reject: {$desc}");
        }
    }

    public function test_includes_technical_support_and_technical_customer_support_roles(): void
    {
        $eligibleTitles = [
            'Technical Support Engineer',
            'Technical Customer Support',
            'Technical Customer Support Specialist',
            'Customer Technical Support Associate',
            'Customer Support Engineer',
            'Application Support Engineer',
            'Cloud Support Associate',
            'IT Support Technician',
            'Software Support Analyst',
            'Help Desk Technician',
            'L1 Technical Support Specialist',
            'Technical Support Intern',
            'Junior Software Engineer',
            'Backend Developer Intern',
            'QA Automation Tester',
        ];

        foreach ($eligibleTitles as $title) {
            $this->assertTrue($this->scraper->isTechnicalSoftwareRole($title), "Should include role: {$title}");
        }

        $ineligibleTitles = [
            'Sales Support Specialist',
            'HR Support Coordinator',
            'Marketing Coordinator',
            'Customer Support Representative',
            'Account Executive',
            'Financial Analyst',
            'Technical Recruiter',
        ];

        foreach ($ineligibleTitles as $title) {
            $this->assertFalse($this->scraper->isTechnicalSoftwareRole($title), "Should exclude role: {$title}");
        }
    }

    public function test_rejects_senior_and_leadership_titles(): void
    {
        $this->assertTrue($this->scraper->isSeniorTitle('Senior Technical Support Engineer'));
        $this->assertTrue($this->scraper->isSeniorTitle('Sr. Software Engineer'));
        $this->assertTrue($this->scraper->isSeniorTitle('Technical Support Lead'));
        $this->assertTrue($this->scraper->isSeniorTitle('Customer Support Manager'));
        $this->assertTrue($this->scraper->isSeniorTitle('Support Engineer III'));

        $this->assertFalse($this->scraper->isSeniorTitle('Technical Support Engineer'));
        $this->assertFalse($this->scraper->isSeniorTitle('Technical Customer Support Associate'));
        $this->assertFalse($this->scraper->isSeniorTitle('Software Engineer Intern'));
        $this->assertFalse($this->scraper->isSeniorTitle('Tier 1 Technical Support'));
    }

    public function test_experience_classification_and_level_mapping(): void
    {
        $this->assertSame('intern', $this->scraper->classifyExperienceLevel('Technical Support Intern', [], null));
        $this->assertSame(1, $this->scraper->getExpLevelId('intern', null));

        $this->assertSame('fresher', $this->scraper->classifyExperienceLevel('Technical Customer Support', [], 0));
        $this->assertSame(2, $this->scraper->getExpLevelId('fresher', 0));

        $this->assertSame('fresher', $this->scraper->classifyExperienceLevel('Technical Support Engineer', [], 1));
        $this->assertSame(3, $this->scraper->getExpLevelId('fresher', 1));

        $this->assertSame('entry-level', $this->scraper->classifyExperienceLevel('Technical Support Engineer', [], 3));
        $this->assertSame(4, $this->scraper->getExpLevelId('entry-level', 3));

        $this->assertSame('experienced', $this->scraper->classifyExperienceLevel('Technical Support Engineer', ['jobRoleCategory' => 'experienced'], null));
    }
}
