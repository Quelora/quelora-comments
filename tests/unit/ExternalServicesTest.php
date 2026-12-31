<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Every remote host written in the code that ships (the PHP, the admin app's source and build, the vendored widget
 * and its WebAssembly modules) is either a service an answer of the readme's FAQ describes, or
 * listed here as never contacted, with the reason (WordPress.org guideline 6; task 5.10, decision D128).
 *
 * A new address in the code fails this test until it is documented or explained. Hosts that come from settings or
 * WordPress rather than from the code (Quelora Cloud's addresses in the connection string, Akismet through its plugin,
 * Gravatar through `get_avatar_url()`, the Detoxifi address an administrator enters) cannot be found by a scan; the
 * readme describes them and the last test checks that it still does.
 */
final class ExternalServicesTest extends TestCase
{
    /**
     * Where the shipped code is, relative to the plugin folder.
     */
    private const SCANNED = ['quelora-comments.php', 'uninstall.php', 'src', 'admin-app/src', 'build', 'widget'];

    /**
     * The file types read: code, styles, data and the WebAssembly modules (read as bytes).
     */
    private const EXTENSIONS = ['php', 'js', 'jsx', 'mjs', 'cjs', 'css', 'json', 'html', 'wasm'];

    /**
     * Hosts the plugin, or a browser showing its pages, contacts: each must be named in the readme's section.
     */
    private const CONTACTED = [
        'comments.quelora.org' => 'Quelora Cloud\'s availability switch (cloud.json), from the server, when an'
            . ' administrator presses "Check availability" in the Cloud tab or connects (decision D165)',
        'api.giphy.com' => 'GIF search and trending, from the server',
        'media.giphy.com' => 'GIF images, from the browsers',
        'challenges.cloudflare.com' => 'Turnstile script (browsers) and verification (server)',
        'www.google.com' => 'reCAPTCHA script (browsers) and verification (server)',
        'commentanalyzer.googleapis.com' => 'Perspective toxicity scoring',
        'translation.googleapis.com' => 'Translation and language detection',
        'ws.detectlanguage.com' => 'Language detection',
        // Embedded players (decision D133): the browsers load them only after a click on a placeholder.
        'www.youtube-nocookie.com' => 'YouTube player, from the browsers after a click (embeds)',
        'player.vimeo.com' => 'Vimeo player, from the browsers after a click (embeds)',
        'open.spotify.com' => 'Spotify player after a click; also the original address of a track',
        'w.soundcloud.com' => 'SoundCloud player, from the browsers after a click (embeds)',
        'www.tiktok.com' => 'TikTok player after a click; also the original address and the privacy policy link',
    ];

    /**
     * Hosts written in the code that nothing contacts, and why.
     */
    private const NEVER_CONTACTED = [
        // Emoji Mart's defaults, which PageConfig replaces with the vendored copy. The widget's own default hosts (API,
        // geolocation, social sign-in, P2P) are left out of its community build (widget PR #51).
        'cdn.jsdelivr.net' => 'Emoji Mart\'s CDN, replaced by the vendored Emoji Mart (PageConfig emoji)',
        // Links an administrator may open, privacy policy and license links, and identifiers.
        'developers.giphy.com' => 'link: where to get a Giphy key (Settings)',
        'developers.perspectiveapi.com' => 'link: where to get a Perspective key (Settings)',
        'giphy.com' => 'privacy policy link; GIF page addresses recognized in comment text',
        'policies.google.com' => 'privacy policy link',
        'quelora.org' => 'links: Quelora Cloud\'s terms and privacy policy (CloudLegal, opened by an administrator);'
            . ' the project\'s address in the license header of the widget\'s service worker (sw.js)',
        'www.youtube.com' => 'link: an embed\'s original address, opened only when a visitor follows it',
        // A member's social accounts (decision D145): each link is a fixed prefix and a handle, opened only when a
        // visitor follows it from the member's profile.
        'instagram.com' => 'link: a member\'s Instagram account in their profile (D145)',
        'x.com' => 'link: a member\'s X account in their profile (D145)',
        'www.linkedin.com' => 'link: a member\'s LinkedIn profile in their profile (D145)',
        'wa.me' => 'link: a member\'s WhatsApp number in their profile (D145)',
        'vimeo.com' => 'link: an embed\'s original address; privacy policy link',
        'soundcloud.com' => 'link: an embed\'s original address; privacy policy link',
        'www.spotify.com' => 'privacy policy link',
        'www.cloudflare.com' => 'privacy policy link',
        'automattic.com' => 'privacy policy link',
        'detectlanguage.com' => 'privacy policy link',
        'opensource.org' => 'license link in the plugin header',
        'github.com' => 'source and license links in comments and headers',
        'mui.com' => 'documentation links in the bundled MUI\'s error messages',
        'fb.me' => 'documentation links in the bundled React\'s error messages',
        'www.w3.org' => 'XML and SVG namespace identifiers',
        'ns.adobe.com' => 'XMP namespace identifier in the image module',
        'example.com' => 'example in a comment',
        'example.test' => 'synthetic sample of the admin app\'s Components tab',
        'wordpress.org' => 'link: the SMTP plugins of the plugin directory, after a failed test e-mail (Settings)',
    ];

    /**
     * Services the readme describes whose hosts a scan cannot find: they come from settings or WordPress.
     */
    private const DOCUMENTED_WITHOUT_HOST = [
        '* **Quelora Cloud',
        '* **Gravatar',
        '* **Akismet',
        '* **Detoxifi',
        '* **WordPress AI Client',
        '* **Gamification packs',
        '* **Browser speech recognition',
    ];

    /**
     * The only PHP files that send a request themselves: WordPress's HTTP API (`wp_remote_*`, `wp_safe_remote_*`,
     * `download_url()`) or Akismet's own client. Every other request goes through the WordPressRemoteHttp transport.
     */
    private const TRANSPORTS = [
        'src/Infrastructure/Http/Remote/WordPressRemoteHttp.php' => 'the transport the services below are given',
        'src/Extensions/Gamification/Packs/PackDownload.php' => '* **Gamification packs',
        'src/Domain/Moderation/Akismet/AkismetSpamFilter.php' => '* **Akismet',
    ];

    /**
     * The PHP files that send requests through the transport (RemoteHttp), each with the readme heading that
     * describes its service.
     */
    private const SENDERS = [
        'src/Cloud/Availability/CloudAvailability.php' => '* **Quelora Cloud availability**',
        'src/Cloud/Http/CloudClient.php' => '* **Quelora Cloud',
        'src/Domain/Moderation/Toxicity/DetoxifiProvider.php' => '* **Detoxifi',
        'src/Domain/Moderation/Toxicity/PerspectiveProvider.php' => '* **Google Perspective API',
        'src/Integrations/Captcha/SiteVerify.php' => '* **Cloudflare Turnstile',
        'src/Integrations/Giphy/GifSearch.php' => '* **Giphy',
        'src/Integrations/Translation/DetectLanguage.php' => '* **Detect Language',
        'src/Integrations/Translation/GoogleTranslate.php' => '* **Google Cloud Translation',
        'src/Integrations/WebPush/PushTransport.php' => '* **Browser push services**',
    ];

    /**
     * The PHP files that pass a request on to the transport they wrap, with no service of their own: the sender
     * that holds them is the one in SENDERS.
     */
    private const RELAYS = [
        'src/Infrastructure/Usage/MeteredRemoteHttp.php' => 'counts each request of the service it wraps',
    ];

    /**
     * The only PHP file that asks a language model: it goes through WordPress's AI Client, whose provider is the
     * site owner's, set up in Settings → Connectors (WordPress.org review of 2026-12-27).
     */
    private const AI_CLIENT = 'src/Integrations/AiClient/WordPressAiClient.php';

    /**
     * Hosts of language model services, the ones the plugin called itself before it asked WordPress's AI Client
     * among them: none is in the shipped code.
     */
    private const AI_SERVICES = [
        'api.openai.com',
        'generativelanguage.googleapis.com',
        'api.x.ai',
        'api.deepseek.com',
        'api.anthropic.com',
    ];

    public function testEveryHostInTheShippedCodeIsDocumentedOrExplained(): void
    {
        $unknown = array_diff_key(self::hostsInCode(), self::CONTACTED, self::NEVER_CONTACTED);

        $this->assertSame(
            [],
            $unknown,
            'New remote hosts: describe each in the readme.txt FAQ and docs/external-services.md and add it to '
            . 'CONTACTED, or add it to NEVER_CONTACTED with the reason. Host => first file.'
        );
    }

    public function testEveryContactedHostIsInTheReadmesExternalServices(): void
    {
        $section = self::externalServices();

        foreach (array_keys(self::CONTACTED) as $host) {
            $this->assertMatchesRegularExpression(
                '/(?<![a-z0-9.-])' . preg_quote($host, '/') . '(?![a-z0-9-])/i',
                $section,
                $host . ' is contacted but not named in the readme.txt FAQ.'
            );
        }
        foreach (self::DOCUMENTED_WITHOUT_HOST as $heading) {
            $this->assertStringContainsString($heading, $section);
        }
    }

    /**
     * Hosts from settings escape the host scan, so the code that sends requests is checked instead: a new caller of
     * WordPress's HTTP API, of PHP's own network functions or of the transport fails here until its service is in
     * the readme and in TRANSPORTS or SENDERS (or it only relays, in RELAYS).
     */
    public function testEveryOutboundRequestIsMadeByADocumentedService(): void
    {
        $transports = [];
        $senders = [];
        $raw = [];
        foreach (self::files(dirname(__DIR__, 2)) as $file) {
            if (!str_ends_with($file, '.php')) {
                continue;
            }
            $relative = substr($file, strlen(dirname(__DIR__, 2)) + 1);
            $code = self::withoutComments((string) file_get_contents($file));
            $wordpress = '/\b(?:wp_(?:safe_)?remote_(?:get|post|head|request)|download_url)\s*\(|\'http_post\'/';
            if (1 === preg_match($wordpress, $code)) {
                $transports[] = $relative;
            }
            if (1 === preg_match('/\$(?:this->)?http->(?:postJson|postForm|get|request)\(/', $code)) {
                $senders[] = $relative;
            }
            if (
                1 === preg_match(
                    '/\b(?:curl_init|curl_exec|fsockopen|pfsockopen|stream_socket_client|socket_connect)\s*\(|'
                    . '\b(?:file_get_contents|fopen|readfile|file)\s*\(\s*[\'"](?:https?|ftp)s?:/i',
                    $code
                )
            ) {
                $raw[] = $relative;
            }
        }

        $this->assertSame([], $raw, 'Requests go through WordPress\'s HTTP API, never PHP\'s own network functions.');
        $expected = array_keys(self::TRANSPORTS);
        sort($expected);
        $this->assertSame($expected, $transports, 'Files that call WordPress\'s HTTP API or Akismet\'s client.');
        $expected = array_merge(array_keys(self::SENDERS), array_keys(self::RELAYS));
        sort($expected);
        $this->assertSame($expected, $senders, 'Files that send requests through the transport.');

        $section = self::externalServices();
        $headings = array_merge(array_values(array_slice(self::TRANSPORTS, 1)), array_values(self::SENDERS));
        foreach ($headings as $heading) {
            $this->assertStringContainsString("\n" . $heading, $section, $heading . ' is not in the readme.txt FAQ.');
        }
    }

    /**
     * A language model is asked through WordPress's AI Client and nowhere else: one file calls it, no address of an
     * AI service is in the shipped code, and the readme describes it.
     */
    public function testALanguageModelIsAskedThroughWordPressAiClientOnly(): void
    {
        $root = dirname(__DIR__, 2);
        $callers = [];
        foreach (self::files($root) as $file) {
            if (!str_ends_with($file, '.php')) {
                continue;
            }
            $code = self::withoutComments((string) file_get_contents($file));
            if (1 === preg_match('/\bwp_ai_client_prompt\s*\(|\bWordPress\\\\AiClient\\\\/', $code)) {
                $callers[] = substr($file, strlen($root) + 1);
            }
        }

        $this->assertSame([self::AI_CLIENT], $callers, 'Files that call WordPress\'s AI Client.');
        $this->assertSame([], array_intersect(self::AI_SERVICES, array_keys(self::hostsInCode())));
        $this->assertStringContainsString("\n* **WordPress AI Client", self::externalServices());
    }

    /**
     * The embedded players' hosts are only the five player origins (plan specs/rich-content.md §8.3): X, Twitter and
     * Instagram are deferred (§4.6), so their addresses are not in the code. The one exception is the link prefix of a
     * member's account (decision D145), `https://x.com/` or `https://instagram.com/` as a whole string, which is no
     * player.
     */
    public function testNoDeferredEmbedProviderIsInTheCode(): void
    {
        $found = self::hostsInCode('#https://(?:x|instagram)\.com/(?=[\'"])#');

        foreach (['x.com', 'twitter.com', 'www.twitter.com', 'platform.twitter.com', 'instagram.com'] as $host) {
            $this->assertArrayNotHasKey($host, $found);
        }
        foreach (array_keys($found) as $host) {
            $this->assertDoesNotMatchRegularExpression('/(^|\.)(twitter|instagram)\.com$/', $host);
        }
    }

    public function testTheListsHoldNoHostTheCodeNoLongerHas(): void
    {
        $found = self::hostsInCode();

        $this->assertSame([], array_keys(array_diff_key(self::CONTACTED + self::NEVER_CONTACTED, $found)));
        $this->assertSame([], array_keys(array_intersect_key(self::CONTACTED, self::NEVER_CONTACTED)));
    }

    /**
     * The hosts of the absolute `http`, `https`, `ws`, `wss`, `stun` and `turn` addresses in the shipped code.
     *
     * @param string|null $ignored A pattern of addresses removed before the scan.
     * @return array<string, string> Host => the first file it appears in.
     */
    private static function hostsInCode(?string $ignored = null): array
    {
        $root = dirname(__DIR__, 2);
        $hosts = [];
        foreach (self::files($root) as $file) {
            $content = (string) file_get_contents($file);
            if (null !== $ignored) {
                $content = (string) preg_replace($ignored, '', $content);
            }
            preg_match_all(
                '#\b(?:(?:https?|wss?)://|(?:stuns?|turns?):)([a-z0-9-]+(?:\.[a-z0-9-]+)+)#i',
                $content,
                $matches
            );
            foreach ($matches[1] as $host) {
                $hosts[strtolower($host)] ??= substr($file, strlen($root) + 1);
            }
        }
        ksort($hosts);

        return $hosts;
    }

    /**
     * @return list<string>
     */
    private static function files(string $root): array
    {
        $files = [];
        foreach (self::SCANNED as $path) {
            $full = $root . '/' . $path;
            if (is_file($full)) {
                $files[] = $full;
                continue;
            }
            $tree = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($full, RecursiveDirectoryIterator::SKIP_DOTS)
            );
            /** @var SplFileInfo $info */
            foreach ($tree as $info) {
                if ($info->isFile() && in_array(strtolower($info->getExtension()), self::EXTENSIONS, true)) {
                    $files[] = $info->getPathname();
                }
            }
        }
        sort($files);
        self::assertNotEmpty($files);

        return $files;
    }

    /**
     * PHP code without its comments, so a function named in a doc comment is not taken for a call.
     */
    private static function withoutComments(string $code): string
    {
        $kept = '';
        foreach (token_get_all($code) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $kept .= is_array($token) ? $token[1] : $token;
        }

        return $kept;
    }

    /**
     * WordPress.org's readme parser appends every section it does not know to the
     * Description and cuts the result at 2,500 words (`Parser::$maximum_field_lengths['section']`, counted as
     * 5,000 pieces of words and the spaces between them), so a longer text would be cut short on the
     * plugin's page (Plugin Check's `readme_parser_warnings_trimmed_section_description`).
     */
    public function testTheDescriptionWithTheSectionsAppendedToItFitsTheDirectorysLimit(): void
    {
        $readme = (string) file_get_contents(dirname(__DIR__, 2) . '/readme.txt');
        $known = ['description', 'installation', 'frequently asked questions', 'faq', 'screenshots', 'changelog',
            'upgrade notice', 'other notes'];
        $parts = preg_split('/^==\s*(.+?)\s*==\s*$/m', $readme, -1, PREG_SPLIT_DELIM_CAPTURE);
        self::assertIsArray($parts);
        $shown = '';
        for ($i = 1; $i < count($parts); $i += 2) {
            $title = strtolower($parts[$i]);
            if ('description' === $title) {
                $shown .= $parts[$i + 1];
            } elseif (!in_array($title, $known, true)) {
                $shown .= $parts[$i] . "\n" . $parts[$i + 1];
            }
        }
        $pieces = preg_split('/(\s+)/u', trim($shown), -1, PREG_SPLIT_DELIM_CAPTURE);
        self::assertIsArray($pieces);

        // A margin of 100 words below the limit, for the parser's own handling of headings and lists.
        $this->assertLessThan(4800, count($pieces), 'Description and the sections appended to it: too many words.');
    }

    /**
     * The readme's list of outside services: one answer of its FAQ, with a bullet for each service.
     */
    private static function externalServices(): string
    {
        $readme = (string) file_get_contents(dirname(__DIR__, 2) . '/readme.txt');
        $answer = '/^= Which outside services does it use, [^\n]+ =$(.*?)^= /ms';
        self::assertSame(1, preg_match($answer, $readme, $match));

        return $match[1];
    }
}
