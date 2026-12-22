<?php
// php tests/php/text.php : masking, path confinement and diff, without a Panel.
namespace Estcool9\McpBridge {
    class Refused extends \RuntimeException {}
}

namespace {
    require __DIR__ . '/../../packages/pelican-bridge/src/Text.php';
    use Estcool9\McpBridge\Text;

    ini_set('zend.assertions', '1');
    ini_set('assert.exception', '1');

    foreach (['../x', 'a/../../x', 'a/..', '..\\x', "a\0b", '/..'] as $bad) {
        try {
            Text::path($bad);
            throw new \Exception('accepted ' . $bad);
        } catch (Estcool9\McpBridge\Refused) {
        }
    }
    assert(Text::path('/a//b/./c/') === 'a/b/c');
    assert(Text::path('/') === '');
    assert(Text::path('..a/b..') === '..a/b..');

    $open = "secret: ''\nsecret: '{{shared_secret}}'\npassword: {{db_password:s1_a}}";
    assert(Text::redact($open) === $open);
    assert(Text::redact("secret: '{{shared_secret}}' fake-tail\npassword: fake-not-a-secret") === "secret: [redacted]\npassword: [redacted]");

    $masked = Text::redact("rcon.password=abc def\napi-key: \"zzz\"\nmotd=hello\njdbc://u:p4ss@db\nAuthorization: Bearer abcdefghijklmnop\nseen topsecret99", ['topsecret99']);
    foreach (['abc def', 'zzz', 'p4ss', 'abcdefghijklmnop', 'topsecret99'] as $secret) {
        assert(!str_contains($masked, $secret), $secret);
    }
    assert(str_contains($masked, 'motd=hello'));

    $diff = Text::diff("a\nb\nc\nd\ne\nf\n", "a\nb\nC\nd\ne\nf\n");
    assert(str_contains($diff, "-c\n+C"), $diff);
    assert(Text::diff("same\n", "same\n") === '');
    assert(mb_strlen(Text::short(['diff' => str_repeat('a', 9000)])['diff']) < 4100);
    echo "text: ok\n";
}
