<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Context;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\IssueBuffer;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use function array_map;
use function class_exists;
use function sort;

use const DIRECTORY_SEPARATOR;

final class InsecureCallTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    #[Override]
    public function setUp(): void
    {
        parent::setUp();

        // Psalm reads a builtin class without a stub from the running PHP, which can lack the xmlreader extension
        if (!class_exists('XMLReader', false)) {
            $this->addStubFile(
                'xmlreader.phpstub',
                '<?php
                    class XMLReader {
                        const LOADDTD = 1;
                        const DEFAULTATTRS = 2;
                        const VALIDATE = 3;
                        const SUBST_ENTITIES = 4;

                        /** @return bool|static */
                        public static function XML(string $source, ?string $encoding = null, int $options = 0) {}

                        /** @return bool|static */
                        public static function open(string $uri, ?string $encoding = null, int $flags = 0) {}

                        public static function fromString(string $source, ?string $encoding = null, int $flags = 0): static {}

                        public static function fromUri(string $uri, ?string $encoding = null, int $flags = 0): static {}

                        /** @param resource $stream */
                        public static function fromStream($stream, ?string $encoding = null, int $flags = 0): static {}

                        public function setParserProperty(int $property, bool $value): bool {}
                    }',
            );
        }
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'strongHashes' => [
                'code' => '<?php
                    function digest(string $data): string {
                        return hash("sha256", $data) . hash("SHA3-512", $data) . hash_hmac("md5", $data, "key");
                    }',
            ],
            'hashAlgorithmTheAnalysisCantTell' => [
                'code' => '<?php
                    function digest(string $algorithm, string $data): string {
                        return (string) hash($algorithm, $data);
                    }',
            ],
            'hashAlgorithmOfAnyEnumCase' => [
                'code' => '<?php
                    enum Algorithm: string {
                        case Md5 = "md5";
                        case Sha256 = "sha256";

                        public function digest(string $data): string {
                            return hash($this->value, $data);
                        }
                    }

                    function digest(string $data, Algorithm $algorithm): string {
                        return hash($algorithm->value, $data);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'hashAlgorithmNamedLikeAnyEnumCase' => [
                'code' => '<?php
                    enum Algorithm {
                        case md5;
                        case sha256;
                    }

                    function digest(string $data, Algorithm $algorithm): string {
                        return hash($algorithm->name, $data);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'authenticatedCipher' => [
                'code' => '<?php
                    function encrypt(string $data, string $key, string $iv): string {
                        return (string) openssl_encrypt($data, "aes-256-gcm", $key, 0, $iv, $tag);
                    }',
            ],
            'cipherOfAnyEnumCase' => [
                'code' => '<?php
                    enum Cipher: string {
                        case Des = "des-ede3-cbc";
                        case Aes = "aes-256-cbc";
                    }

                    function encrypt(string $data, string $key, string $iv, Cipher $cipher): string {
                        return (string) openssl_encrypt($data, $cipher->value, $key, 0, $iv);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'unseededRandomNumbers' => [
                'code' => '<?php
                    mt_srand();
                    echo mt_rand(), rand(), random_int(0, 10);',
            ],
            'mersenneTwisterSeededWithNull' => [
                'code' => '<?php
                    mt_srand(null);
                    echo (new Random\Randomizer(new Random\Engine\Mt19937(null)))->getInt(0, 10);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'unseededMersenneTwister' => [
                'code' => '<?php
                    echo (new Random\Randomizer(new Random\Engine\Mt19937()))->getInt(0, 10);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'secureCookies' => [
                'code' => '<?php
                    function remember(string $session): void {
                        setcookie("session", $session, 0, "/", "", true, true);
                        setcookie("session", $session, ["secure" => true, "httponly" => true]);
                        setrawcookie("session", $session, secure: true);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'cookieWhoseSecureFlagTheAnalysisCantTell' => [
                'code' => '<?php
                    function remember(string $session, bool $https, array $options): void {
                        setcookie("session", $session, 0, "/", "", $https);
                        setcookie("session", $session, $options);
                    }',
            ],
            'xmlParsedWithoutLoadingExternalEntities' => [
                'code' => '<?php
                    /** @param non-empty-string $xml */
                    function parse(string $xml): void {
                        simplexml_load_string($xml, SimpleXMLElement::class, LIBXML_NONET);
                        (new DOMDocument())->loadXML($xml);
                    }',
            ],
        ];
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerInvalidCodeParse(): iterable
    {
        return [
            'md5' => [
                'code' => '<?php
                    function digest(string $data): string {
                        return md5($data);
                    }',
                'error_message' => 'WeakHash',
            ],
            'sha1Algorithm' => [
                'code' => '<?php
                    function digest(string $data): string {
                        return hash("SHA1", $data);
                    }',
                'error_message' => 'WeakHash',
            ],
            'weakAlgorithmOneOfThePossibleOnes' => [
                'code' => '<?php
                    function digest(string $data, bool $legacy): string {
                        return hash($legacy ? "md5" : "sha256", $data);
                    }',
                'error_message' => 'WeakHash',
            ],
            'weakAlgorithmOfOneEnumCase' => [
                'code' => '<?php
                    enum Algorithm: string {
                        case Md5 = "md5";
                        case Sha256 = "sha256";
                    }

                    function digest(string $data): string {
                        return hash(Algorithm::Md5->value, $data);
                    }',
                'error_message' => 'WeakHash',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'weakAlgorithmOfOneOfTwoEnumCases' => [
                'code' => '<?php
                    enum Algorithm: string {
                        case Md5 = "md5";
                        case Sha256 = "sha256";
                        case Sha512 = "sha512";
                    }

                    function digest(string $data, bool $legacy): string {
                        $algorithm = $legacy ? Algorithm::Md5 : Algorithm::Sha256;
                        return hash($algorithm->value, $data);
                    }',
                'error_message' => 'WeakHash',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'weakAlgorithmOfEveryEnumCase' => [
                'code' => '<?php
                    enum Algorithm: string {
                        case Md5 = "md5";
                        case Sha1 = "sha1";
                    }

                    function digest(string $data, Algorithm $algorithm): string {
                        return hash($algorithm->value, $data);
                    }',
                'error_message' => 'WeakHash',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'weakAlgorithmOfAPropertyNamedValue' => [
                'code' => '<?php
                    final class Algorithm {
                        /** @var "md5"|"sha256" */
                        public string $value = "sha256";
                    }

                    function digest(string $data, Algorithm $algorithm): string {
                        return hash($algorithm->value, $data);
                    }',
                'error_message' => 'WeakHash',
            ],
            'desCipher' => [
                'code' => '<?php
                    function encrypt(string $data, string $key): string {
                        return (string) openssl_encrypt($data, "des-ede3-cbc", $key, 0, "12345678");
                    }',
                'error_message' => 'WeakCipher',
            ],
            'ecbMode' => [
                'code' => '<?php
                    function decrypt(string $data, string $key): string {
                        return (string) openssl_decrypt($data, "AES-256-ECB", $key);
                    }',
                'error_message' => 'WeakCipher',
            ],
            'seededMtRand' => [
                'code' => '<?php
                    function token(int $seed): int {
                        mt_srand($seed);
                        return mt_rand();
                    }',
                'error_message' => 'WeakRandom',
            ],
            'mtRandSeededWithNullBeforePhp83' => [
                'code' => '<?php
                    mt_srand(null);
                    echo mt_rand();',
                'error_message' => 'WeakRandom',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'seededMersenneTwister' => [
                'code' => '<?php
                    function token(int $seed): int {
                        return (new Random\Randomizer(new Random\Engine\Mt19937($seed)))->getInt(0, 10);
                    }',
                'error_message' => 'WeakRandom',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'cookieWithoutSecureFlag' => [
                'code' => '<?php
                    function remember(string $session): void {
                        setcookie("session", $session);
                    }',
                'error_message' => 'InsecureCookie',
            ],
            'cookieWithTheSecureFlagOff' => [
                'code' => '<?php
                    function remember(string $session): void {
                        setcookie("session", $session, 0, "/", "", false, true);
                    }',
                'error_message' => 'InsecureCookie',
            ],
            'cookieOptionsWithoutSecureFlag' => [
                'code' => '<?php
                    function remember(string $session): void {
                        setcookie("session", $session, ["httponly" => true, "samesite" => "Strict"]);
                    }',
                'error_message' => 'InsecureCookie',
            ],
            'xmlParsedSubstitutingEntities' => [
                'code' => '<?php
                    function parse(string $xml): void {
                        simplexml_load_string($xml, SimpleXMLElement::class, LIBXML_NOENT);
                    }',
                'error_message' => 'XmlExternalEntity',
            ],
            'domDocumentLoadingTheDtd' => [
                'code' => '<?php
                    function parse(string $xml): void {
                        (new DOMDocument())->loadXML($xml, LIBXML_DTDLOAD | LIBXML_NONET);
                    }',
                'error_message' => 'XmlExternalEntity',
            ],
            'subclassOfDomDocument' => [
                'code' => '<?php
                    final class Document extends DOMDocument {}

                    function parse(string $xml): void {
                        (new Document())->loadXML($xml, LIBXML_NOENT);
                    }',
                'error_message' => 'XmlExternalEntity',
            ],
            'xmlReaderXmlSubstitutingEntities' => [
                'code' => '<?php
                    XMLReader::XML("<root/>", null, LIBXML_NOENT | LIBXML_DTDLOAD);',
                'error_message' => 'XmlExternalEntity',
            ],
            'xmlReaderOpenLoadingTheDtd' => [
                'code' => '<?php
                    function parse(XMLReader $reader, string $uri): void {
                        $reader->open($uri, null, LIBXML_DTDLOAD);
                    }',
                'error_message' => 'XmlExternalEntity',
            ],
            'xmlReaderFromStringSubstitutingEntities' => [
                'code' => '<?php
                    XMLReader::fromString("<root/>", flags: LIBXML_NOENT);',
                'error_message' => 'XmlExternalEntity',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'xmlReaderFromUriLoadingTheDtd' => [
                'code' => '<?php
                    function parse(string $uri): void {
                        XMLReader::fromUri($uri, null, LIBXML_DTDLOAD);
                    }',
                'error_message' => 'XmlExternalEntity',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'xmlReaderFromStreamSubstitutingEntities' => [
                'code' => '<?php
                    /** @param resource $stream */
                    function parse($stream): void {
                        XMLReader::fromStream($stream, flags: LIBXML_NOENT);
                    }',
                'error_message' => 'XmlExternalEntity',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'xmlReaderEnablingEntitySubstitution' => [
                'code' => '<?php
                    function configure(XMLReader $reader): void {
                        $reader->setParserProperty(XMLReader::SUBST_ENTITIES, true);
                    }',
                'error_message' => 'XmlExternalEntity',
            ],
            'xmlReaderEnablingDtdLoading' => [
                'code' => '<?php
                    function configure(XMLReader $reader): void {
                        $reader->setParserProperty(XMLReader::LOADDTD, true);
                    }',
                'error_message' => 'XmlExternalEntity',
            ],
            'xmlReaderEnablingDefaultAttributes' => [
                'code' => '<?php
                    function configure(XMLReader $reader): void {
                        $reader->setParserProperty(XMLReader::DEFAULTATTRS, true);
                    }',
                'error_message' => 'XMLReader::DEFAULTATTRS makes the parser load the external DTD',
            ],
            'xmlReaderEnablingValidation' => [
                'code' => '<?php
                    function configure(XMLReader $reader): void {
                        $reader->setParserProperty(XMLReader::VALIDATE, true);
                    }',
                'error_message' => 'XMLReader::VALIDATE makes the parser load the external DTD',
            ],
            'xmlReaderEnablingOneOfSeveralParserProperties' => [
                'code' => '<?php
                    function configure(XMLReader $reader, bool $enabled, int $property): void {
                        $reader->setParserProperty(XMLReader::SUBST_ENTITIES, false);
                        $reader->setParserProperty(XMLReader::SUBST_ENTITIES, $enabled);
                        $reader->setParserProperty($property, true);
                        $reader->setParserProperty($enabled ? XMLReader::LOADDTD : XMLReader::SUBST_ENTITIES, true);
                    }',
                'error_message' => 'XmlExternalEntity - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:',
            ],
            'xmlReaderSubclassWithNamedFlags' => [
                'code' => '<?php
                    final class Reader extends XMLReader {}

                    function parse(string $uri): void {
                        Reader::open($uri, flags: LIBXML_NOENT);
                    }',
                'error_message' => 'XmlExternalEntity',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'xmlReaderSubclassEnablingEntitySubstitution' => [
                'code' => '<?php
                    final class Reader extends XMLReader {}

                    function configure(Reader $reader): void {
                        $reader->setParserProperty(value: true, property: 4);
                    }',
                'error_message' => 'XmlExternalEntity',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
        ];
    }

    public function testAnInsecureCallIsReportedWhenItsArgumentsHaveTheWrongType(): void
    {
        $this->testConfig->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, '<?php
            function digest(array $data): string {
                return md5($data);
            }');

        $this->analyzeFile($file_path, new Context(), false);

        $types = array_map(
            static fn(IssueData $issue): string => $issue->type,
            IssueBuffer::getIssuesDataForFile($file_path),
        );
        sort($types);

        $this->assertSame(['InvalidArgument', 'WeakHash'], $types);
    }
}
