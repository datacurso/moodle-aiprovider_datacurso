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

use aiprovider_datacurso\local\request_in_progress;
use aiprovider_datacurso\local\request_limit_exceeded;
use aiprovider_datacurso\local\request_limit_unavailable;
use core_ai\aiactions\generate_text;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Uri;
use Psr\Http\Message\UriInterface;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../fixtures/site_licence_helper.php');
require_once(__DIR__ . '/../fixtures/fake_transport_client.php');

/**
 * The text of a refusal of a service is the string of this plugin named by `message.string_id`, in the language and
 * time zone of the user, with `message.string` as the fallback. What happens is decided by `detail`.
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \aiprovider_datacurso\local\service_refusal
 * @covers     \aiprovider_datacurso\httpclient\datacurso_api_base
 * @covers     \aiprovider_datacurso\abstract_processor
 */
final class service_message_test extends \advanced_testcase {
    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        \aiprovider_datacurso\site_licence_helper::enable(true);
        \aiprovider_datacurso\site_licence_helper::set_key('test-key');
        $this->setUser($this->getDataGenerator()->create_user(['timezone' => 'Pacific/Auckland']));
    }

    /**
     * Body of a refusal of a service.
     *
     * @param string $detail Reason.
     * @param string|null $stringid Id of the string, null for a service without messages.
     * @param array $args Arguments of the string.
     * @param string $text Fallback text.
     * @param int|null $resetat Reset time at the top of the body.
     * @return string
     */
    private function refusal(
        string $detail,
        ?string $stringid,
        array $args = [],
        string $text = 'Fallback text.',
        ?int $resetat = null
    ): string {
        $body = ['detail' => $detail, 'reset_at' => $resetat];
        if ($stringid !== null) {
            $body['message'] = ['string_id' => $stringid, 'string' => $text, 'string_args' => (object) $args];
        }
        return json_encode($body);
    }

    /**
     * What a plugin client throws for an answer.
     *
     * @param int $status HTTP status.
     * @param string $body Body of the answer.
     * @return \Throwable
     */
    private function client_throws(int $status, string $body): \Throwable {
        $curl = new fake_curl();
        $curl->enqueue($body, $status);
        try {
            (new fake_transport_client($curl, 'local_socialcert'))->request('POST', '/certificate/answer', []);
        } catch (\Throwable $e) {
            $this->resetDebugging();
            return $e;
        }
        $this->fail('The answer must be refused.');
    }

    /**
     * What the core AI processor reports for an answer.
     *
     * @param int $status HTTP status.
     * @param string $body Body of the answer.
     * @return \core_ai\aiactions\responses\response_base
     */
    private function processor_answers(int $status, string $body) {
        global $USER;
        $mock = new MockHandler([new Response($status, [], $body)]);
        \core\di::set(\core\http_client::class, new \core\http_client(['handler' => HandlerStack::create($mock)]));
        $action = new generate_text(\context_system::instance()->id, (int) $USER->id, 'hi');
        $provider = \aiprovider_datacurso\site_licence_helper::get_provider();
        $processor = new class ($provider, $action) extends \aiprovider_datacurso\process_generate_text {
            #[\Override]
            protected function get_endpoint(): UriInterface {
                return new Uri('https://example.invalid/provider/chat/completions');
            }
        };
        $response = $processor->process();
        $this->resetDebugging();
        return $response;
    }

    /**
     * Reset time as the user sees it: formatted with userdate in the time zone of the user.
     *
     * @param int $resetat Unix time.
     * @return string
     */
    private function shown(int $resetat): string {
        return \aiprovider_datacurso\local\reset_time::format($resetat);
    }

    /**
     * A limit refusal shows the string of the service, with the reset time in the time zone of the user.
     */
    public function test_request_limit_exceeded_uses_the_string_and_the_user_time_zone(): void {
        $resetat = time() + 1800;
        $args = ['reset_at' => $resetat, 'limit' => 5];
        $body = $this->refusal('request_limit_exceeded', 'request_limit_exceeded', $args, 'Limit.', $resetat);

        $e = $this->client_throws(429, $body);

        $this->assertInstanceOf(request_limit_exceeded::class, $e);
        $this->assertSame('error_ratelimit_exceeded', $e->errorcode);
        $expected = get_string('error_ratelimit_exceeded', 'aiprovider_datacurso', $this->shown($resetat));
        $this->assertSame($expected, $e->getMessage());
        $this->assertStringNotContainsString('Limit.', $e->getMessage());
        $this->assertSame('Pacific/Auckland', \core_date::get_user_timezone());
        $this->assertNotSame(
            \aiprovider_datacurso\local\reset_time::format($resetat, null, 'UTC'),
            $this->shown($resetat),
            'The reset time follows the time zone of the user.'
        );
    }

    /**
     * The Spanish string is shown in a Spanish session.
     */
    public function test_the_string_is_translated(): void {
        if (!get_string_manager()->translation_exists('es')) {
            $this->markTestSkipped('The Spanish language pack is not installed.');
        }
        force_current_language('es');
        $e = $this->client_throws(429, $this->refusal('request_in_progress', 'request_in_progress', [], 'Busy.'));

        $this->assertInstanceOf(request_in_progress::class, $e);
        $this->assertSame(get_string('error_request_in_progress', 'aiprovider_datacurso'), $e->getMessage());
        $this->assertStringContainsString('en curso', $e->getMessage());
    }

    /**
     * An id this plugin has no string for shows the text of the service, as plain text.
     */
    public function test_an_unknown_string_id_falls_back_to_the_text_of_the_service(): void {
        $body = $this->refusal('request_in_progress', 'brand_new_string', [], '<b>Please</b> wait <script>alert(1)</script>a bit.');

        $e = $this->client_throws(429, $body);

        $this->assertInstanceOf(request_in_progress::class, $e);
        $this->assertSame('Please wait alert(1)a bit.', $e->getMessage());
    }

    /**
     * No angle bracket survives in the text of a service, so no markup can be built from it in any page that shows it.
     */
    public function test_the_text_of_the_service_has_no_angle_brackets(): void {
        $body = $this->refusal('request_in_progress', 'unknown_id', [], 'Wait 5 > 3 <img src=x onerror=alert(1)> or <script');

        $e = $this->client_throws(429, $body);

        $this->assertStringNotContainsString('<', $e->getMessage());
        $this->assertStringNotContainsString('>', $e->getMessage());
        $this->assertStringContainsString('Wait 5', $e->getMessage());
    }

    /**
     * A text of the service is cut to a bounded length.
     */
    public function test_the_text_of_the_service_is_bounded(): void {
        $body = $this->refusal('request_in_progress', 'unknown_id', [], str_repeat('a', 5000));

        $e = $this->client_throws(429, $body);

        $this->assertSame(300, \core_text::strlen($e->getMessage()));
    }

    /**
     * An id of a string that exists but is not one of the refusals is never used: the text of the service is shown.
     */
    public function test_only_the_strings_of_the_refusals_can_be_named(): void {
        $body = $this->refusal('request_in_progress', 'privacy:metadata', [], 'Busy.');

        $e = $this->client_throws(429, $body);

        $this->assertSame('Busy.', $e->getMessage());
    }

    /**
     * What happens is decided by `detail`, not by the id of the string.
     */
    public function test_the_behaviour_follows_the_detail_and_not_the_string_id(): void {
        $e = $this->client_throws(429, $this->refusal('request_in_progress', 'request_limit_exceeded', [], 'Other.'));

        $this->assertInstanceOf(request_in_progress::class, $e);
        $this->assertSame('error_request_in_progress', $e->errorcode);
    }

    /**
     * The reset time may come only inside the arguments of the string: it is bounded and shown the same way.
     */
    public function test_the_reset_time_of_the_string_arguments_is_used_when_the_body_has_none(): void {
        $resetat = time() + 1200;
        $body = $this->refusal('request_limit_exceeded', 'request_limit_exceeded', ['reset_at' => (string) $resetat], 'x', null);

        $e = $this->client_throws(429, $body);

        $this->assertInstanceOf(request_limit_exceeded::class, $e);
        $this->assertSame($resetat, $e->resetat);
        $this->assertStringContainsString($this->shown($resetat), $e->getMessage());

        $hostile = $this->refusal('request_limit_exceeded', 'request_limit_exceeded', ['reset_at' => 99999999999], 'x', null);
        $this->assertLessThanOrEqual(time() + 5, $this->client_throws(429, $hostile)->resetat);
    }

    /**
     * An answer without message (an older service) keeps the text it always had.
     */
    public function test_an_answer_without_message_keeps_the_usual_text(): void {
        $resetat = time() + 600;

        $e = $this->client_throws(429, $this->refusal('request_limit_exceeded', null, [], '', $resetat));

        $expected = get_string('error_ratelimit_exceeded', 'aiprovider_datacurso', $this->shown($resetat));
        $this->assertSame($expected, $e->getMessage());
    }

    /**
     * Both texts of the 503 of the limit are the refusal, and its message is the string of the service.
     *
     * @param string $detail Detail of the 503.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('unavailable_details_provider')]
    public function test_limit_unavailable_shows_its_string(string $detail): void {
        $e = $this->client_throws(503, $this->refusal($detail, 'request_limit_unavailable', [], 'Unavailable.'));

        $this->assertInstanceOf(request_limit_unavailable::class, $e);
        $this->assertSame('request_limit_unavailable', $e->errorcode);
        $this->assertSame(get_string('request_limit_unavailable', 'aiprovider_datacurso'), $e->getMessage());
        // The AJAX layer rebuilds the text from the error code, so the code alone must give the dedicated text.
        $this->assertSame($e->getMessage(), get_string($e->errorcode, $e->module, $e->a));
    }

    /**
     * Details of the 503 of the limit.
     *
     * @return array
     */
    public static function unavailable_details_provider(): array {
        return [
            'plugins service' => ['request_limit_unavailable'],
            'course service' => ['Request limit unavailable'],
        ];
    }

    /**
     * A 503 of anything else keeps the generic error.
     */
    public function test_another_503_stays_the_generic_error(): void {
        $e = $this->client_throws(503, $this->refusal('model overloaded', 'request_limit_unavailable', [], 'x'));

        $this->assertNotInstanceOf(request_limit_unavailable::class, $e);
        $this->assertSame('httperror', $e->errorcode);
    }

    /**
     * A 429 that says the license reached its maximum number of sites shows its string, not the request limit one.
     */
    public function test_the_site_limit_of_the_license_shows_its_string(): void {
        $body = $this->refusal('request_site_limit_reached', 'request_site_limit_reached', [], 'Too many sites.');
        $e = $this->client_throws(429, $body);

        $this->assertNotInstanceOf(request_limit_exceeded::class, $e);
        $this->assertSame('request_site_limit_reached', $e->errorcode);
        $this->assertSame(get_string('request_site_limit_reached', 'aiprovider_datacurso'), $e->getMessage());
        $this->assertStringContainsString('sites', $e->getMessage());
    }

    /**
     * A 401 that says the signature is invalid shows its string; any other 401 stays the generic error.
     */
    public function test_a_rejected_signature_shows_its_string(): void {
        $body = $this->refusal('request_signature_invalid', 'request_signature_invalid', [], 'Bad signature.');
        $e = $this->client_throws(401, $body);

        $this->assertSame('request_signature_invalid', $e->errorcode);
        $this->assertSame(get_string('request_signature_invalid', 'aiprovider_datacurso'), $e->getMessage());

        $other = $this->client_throws(401, '{"detail":"nope"}');
        $this->assertSame('httperror', $other->errorcode);
    }

    /**
     * The credit limit (403) shows the string of the service with the reset time too.
     */
    public function test_the_credit_limit_shows_the_string_with_the_reset_time(): void {
        $resetat = time() + 3000;
        $body = $this->refusal('rate_limit_exceeded', 'rate_limit_exceeded', ['reset_at' => $resetat], 'Credits.', $resetat);

        $e = $this->client_throws(403, $body);

        $this->assertInstanceOf(request_limit_exceeded::class, $e);
        $expected = get_string('error_ratelimit_exceeded', 'aiprovider_datacurso', $this->shown($resetat));
        $this->assertSame($expected, $e->getMessage());
    }

    /**
     * A limit refusal that carries no reset time says to try later, instead of ending in a missing moment.
     */
    public function test_a_limit_refusal_without_a_reset_time_says_to_try_later(): void {
        $body = $this->refusal('rate_limit_exceeded', 'rate_limit_exceeded', [], 'Credits.');

        $e = $this->client_throws(403, $body);

        $this->assertSame(get_string('error_ratelimit_exceeded_later', 'aiprovider_datacurso'), $e->getMessage());
        $this->assertSame(
            'You have reached the AI usage limit. Please try again later.',
            get_string('error_ratelimit_exceeded_later', 'aiprovider_datacurso')
        );
    }

    /**
     * The processors of the core AI actions show the same texts.
     */
    public function test_the_processors_show_the_same_texts(): void {
        $resetat = time() + 1800;
        $limit = $this->processor_answers(
            429,
            $this->refusal('request_limit_exceeded', 'request_limit_exceeded', ['reset_at' => $resetat], 'x', $resetat)
        );
        $this->assertFalse($limit->get_success());
        $this->assertSame(
            get_string('error_ratelimit_exceeded', 'aiprovider_datacurso', $this->shown($resetat)),
            $limit->get_errormessage()
        );

        $unavailable = $this->processor_answers(503, $this->refusal('request_limit_unavailable', 'request_limit_unavailable'));
        $this->assertSame(get_string('request_limit_unavailable', 'aiprovider_datacurso'), $unavailable->get_errormessage());

        $signature = $this->processor_answers(401, $this->refusal('request_signature_invalid', 'request_signature_invalid'));
        $this->assertSame(get_string('request_signature_invalid', 'aiprovider_datacurso'), $signature->get_errormessage());

        $fallback = $this->processor_answers(429, $this->refusal('request_in_progress', 'unknown_id', [], 'Busy <i>now</i>.'));
        $this->assertSame('Busy now.', $fallback->get_errormessage());
    }

    /**
     * Every string a refusal can show exists in English and Spanish.
     *
     * @param string $lang Language code.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('languages_provider')]
    public function test_the_strings_of_the_refusals_exist_in_english_and_spanish(string $lang): void {
        $keys = ['error_ratelimit_exceeded', 'error_request_in_progress', 'request_limit_unavailable', 'request_signature_invalid'];
        foreach ($keys as $key) {
            $text = get_string_manager()->get_string($key, 'aiprovider_datacurso', '14 Dec', $lang);
            $this->assertStringNotContainsString('[[', $text, "{$key} in {$lang}");
        }
        $limit = get_string_manager()->get_string('error_ratelimit_exceeded', 'aiprovider_datacurso', '14 Dec', $lang);
        $this->assertStringContainsString('14 Dec', $limit);
    }

    /**
     * The four refusals read as approved, in English and in Spanish with "usted", and the limit takes a relative moment.
     */
    public function test_the_refusals_read_as_approved(): void {
        global $CFG;
        // The test site has English only; the plugin ships its Spanish strings, so the language only has to exist.
        $langdir = $CFG->dataroot . '/lang/es';
        if (!is_dir($langdir)) {
            mkdir($langdir, $CFG->directorypermissions, true);
        }
        file_put_contents(
            $langdir . '/langconfig.php',
            "<?php\n\$string['thislanguage'] = 'Espanol';\n\$string['thislanguageint'] = 'Spanish';\n"
        );
        $sm = get_string_manager();
        $sm->reset_caches();
        $when = 'today at 9:03 PM';
        $this->assertSame(
            'You have reached the AI usage limit. You can use it again today at 9:03 PM.',
            $sm->get_string('error_ratelimit_exceeded', 'aiprovider_datacurso', $when, 'en')
        );
        $this->assertSame(
            'This licence is already used on the maximum number of sites allowed. Please tell the site administrator.',
            $sm->get_string('request_site_limit_reached', 'aiprovider_datacurso', null, 'en')
        );
        $this->assertSame(
            'Your AI usage limit could not be checked right now, so the request was not sent. '
                . 'Please try again in a few minutes.',
            $sm->get_string('request_limit_unavailable', 'aiprovider_datacurso', null, 'en')
        );
        $this->assertSame(
            'It could not be confirmed that the request comes from this site. Please try again; '
                . 'if it keeps happening, tell the site administrator.',
            $sm->get_string('request_signature_invalid', 'aiprovider_datacurso', null, 'en')
        );

        $this->assertSame(
            'Alcanzó el límite de uso de IA. Podrá volver a usarla hoy a las 9:03 p. m.',
            $sm->get_string('error_ratelimit_exceeded', 'aiprovider_datacurso', 'hoy a las 9:03 p. m.', 'es')
        );
        $this->assertSame(
            'Esta licencia ya se usa en el número máximo de sitios permitidos. Avise al administrador del sitio.',
            $sm->get_string('request_site_limit_reached', 'aiprovider_datacurso', null, 'es')
        );
        $this->assertSame(
            'No se pudo comprobar su límite de uso de IA en este momento, así que la solicitud no se envió. '
                . 'Inténtelo de nuevo en unos minutos.',
            $sm->get_string('request_limit_unavailable', 'aiprovider_datacurso', null, 'es')
        );
        $this->assertSame(
            'No se pudo confirmar que la solicitud viene de este sitio. Inténtelo de nuevo; '
                . 'si sigue pasando, avise al administrador del sitio.',
            $sm->get_string('request_signature_invalid', 'aiprovider_datacurso', null, 'es')
        );
    }

    /**
     * Languages the refusals are translated to.
     *
     * @return array
     */
    public static function languages_provider(): array {
        return ['English' => ['en'], 'Spanish' => ['es']];
    }
}
