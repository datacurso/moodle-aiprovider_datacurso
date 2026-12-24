<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace aiprovider_datacurso\httpclient;

/**
 * Class ai_course_api
 *
 * HTTP client for the Datacurso AI service for course generation.
 *
 * @package    aiprovider_datacurso
 * @copyright  2025 Industria Elearning
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class ai_course_api extends datacurso_api_base {
    /** Default base URL for the standard DataCurso course AI service. */
    private const DEFAULT_BASE_URL = 'https://course-ai-v2.datacurso.com/api/v1';

    /** Base URL for the EU-hosted DataCurso course AI service. */
    private const DEFAULT_BASE_URL_EU = 'https://eu.course-ai-v2.datacurso.com/api/v1';

    /** Component whose settings hold the course service URL of the site. */
    private const URL_SETTINGS_COMPONENT = 'local_coursegen';

    /** Setting holding the URL override of the standard region. */
    public const URL_SETTING = 'datacurso_service_url';

    /** Setting holding the URL override of the European region. */
    public const URL_SETTING_EU = 'datacurso_service_url_eu';

    /**
     * Constructor.
     *
     * The base URL is, in this order: the URL passed for the region of the site, the URL the development
     * settings of Course Creator AI configure for that region (the one the generation requests of the site use)
     * and the production URL of that region. The European region never uses the standard URL.
     *
     * @param string|null $licensekey The license key obtained from Datacurso SHOP.
     * @param string|null $baseurl Optional standard-region base URL to override the default endpoint.
     * @param string|null $baseurleu Optional EU-region base URL to override the default endpoint.
     * @param string|null $callercomponent Plugin that makes the requests, for example "local_coursegen"; see the parent.
     * @param int|null $tenantid Tenant the requests are made for; null is the tenant of the current user.
     */
    public function __construct(
        ?string $licensekey = null,
        ?string $baseurl = null,
        ?string $baseurleu = null,
        ?string $callercomponent = null,
        ?int $tenantid = null
    ) {
        $iseu = ($licensekey === null && $tenantid === null)
            ? $this->is_for_ue()
            : self::is_license_for_ue($licensekey, $tenantid);
        if ($iseu) {
            $finalbaseurl = $baseurleu ?? self::configured_base_url(true);
        } else {
            $finalbaseurl = $baseurl ?? self::configured_base_url(false);
        }

        parent::__construct($finalbaseurl, $licensekey, $tenantid, $callercomponent);
    }

    /**
     * The base URL a region uses when no URL is passed to the constructor.
     *
     * @param bool $eu True for the European region.
     * @return string The base URL.
     */
    public static function configured_base_url(bool $eu): string {
        $url = (string) get_config(self::URL_SETTINGS_COMPONENT, $eu ? self::URL_SETTING_EU : self::URL_SETTING);
        if ($url !== '') {
            return $url;
        }
        return $eu ? self::DEFAULT_BASE_URL_EU : self::DEFAULT_BASE_URL;
    }
}
