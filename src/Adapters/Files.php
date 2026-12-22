<?php

namespace Estcool9\McpBridge\Adapters;

use App\Enums\SubuserPermission as P;
use App\Models\Server;
use App\Models\User;
use App\Repositories\Daemon\DaemonFileRepository;
use Estcool9\McpBridge\Refused;
use Estcool9\McpBridge\Text;
use Throwable;

/**
 * Server files through Wings, which confines every path to the server folder. Symlinks are listed but
 * never read or written here, key files stay closed, and nothing is destroyed on the first delete.
 */
class Files
{
    private const MAX_FILE = 262144;

    private const MAX_OUTPUT = 24000;

    private const KEY_FILE = '/(\.(pem|key|p12|pfx|jks|keystore)|(^|\/)id_(rsa|ecdsa|ed25519))$/i';

    public function run(string $action, array $params, User $user, Server $server): array
    {
        return match ($action) {
            'files' => $this->list($server, Text::path($params['path'] ?? ''), $params['search'] ?? null, (int) ($params['page'] ?? 1)),
            'read' => $this->read($server, Text::path($params['path']), (int) ($params['from_line'] ?? 1), (int) ($params['lines'] ?? 200)),
            'file_write' => $this->write($user, $server, $params),
            'file_rename' => $this->move($server, $params),
            'file_delete' => $this->delete($server, $params),
        };
    }

    /** The unmasked content of a kept version, to put it back. */
    public function raw(Server $server, string $path): string
    {
        $entry = $this->entry($server, $path) ?? throw new Refused("The kept version /$path is gone.", 404);

        return $this->content($server, $path, $entry);
    }

    /** Checks a change and describes it. The result is what will be executed after approval. */
    public function preview(string $action, array $params, User $user, Server $server): array
    {
        $path = $this->target($params['path']);
        $entry = $this->entry($server, $path);

        if ($action === 'file_delete') {
            $entry ?? throw new Refused("No such file: /$path", 404);
            $permanent = str_starts_with($path, '.mcp-trash/');

            return ['params' => ['path' => $path], 'preview' => [
                'delete' => "/$path",
                'type' => $entry['directory'] ? 'folder with everything in it' : 'file',
                'bytes' => $entry['size'],
                'effect' => $permanent ? 'Permanent: it cannot be undone.' : 'Moved to /.mcp-trash, where it can be recovered.',
            ]];
        }

        if ($action === 'file_rename') {
            $entry ?? throw new Refused("No such file: /$path", 404);
            $to = $this->target($params['to']);
            if ($this->entry($server, $to)) {
                throw new Refused("/$to already exists.");
            }

            return ['params' => ['path' => $path, 'to' => $to], 'preview' => ['rename' => "/$path", 'to' => "/$to"]];
        }

        if (isset($params['content']) === isset($params['edits'])) {
            throw new Refused('Give either "content" or "edits".');
        }
        if (!$entry && !$user->can(P::FileCreate, $server)) {
            throw new Refused('You may not create files on this server.', 403);
        }
        $old = $entry ? $this->content($server, $path, $entry) : null;

        if (isset($params['edits'])) {
            $old ?? throw new Refused("No such file: /$path. Use \"content\" to create it.", 404);
            $new = $old;
            foreach ($params['edits'] as $edit) {
                $find = $edit['find'] ?? null;
                $replace = $edit['replace'] ?? null;
                if (!is_string($find) || $find === '' || !is_string($replace)) {
                    throw new Refused('Each edit needs a non-empty "find" and a "replace".');
                }
                $count = substr_count($new, $find);
                if ($count !== 1) {
                    throw new Refused($count ? "\"$find\" occurs $count times: include more of the line." : "\"$find\" was not found in the file.");
                }
                $new = str_replace($find, $replace, $new);
            }
        } else {
            $new = (string) $params['content'];
        }
        if (str_contains($new, Text::HIDDEN) && !str_contains((string) $old, Text::HIDDEN)) {
            throw new Refused('The new content contains "' . Text::HIDDEN . '": writing it would destroy the real secret. Use "edits" on the other lines.');
        }
        if (strlen($new) > self::MAX_FILE) {
            throw new Refused('The file would be too large.');
        }
        if ($new === $old) {
            throw new Refused('Nothing would change.');
        }

        Core::fill($server, $user, $new); // refuse now what would fail after approval

        // The diff is made on the masked texts, so a changed secret shows as a changed line without values.
        $diff = Text::diff($this->shown($server, $path, (string) $old), Core::mask($server, $new));
        if ($diff === '') {
            $diff = '(only masked secret values change)';
        }

        return [
            'params' => ['path' => $path, 'new' => $new, 'base' => $old === null ? null : hash('sha256', $old)],
            'preview' => ['file' => "/$path", 'change' => $old === null ? 'new file' : 'edit', 'diff' => $diff, 'backup' => $old === null ? null : 'the current version is copied to /.mcp-backups first'],
        ];
    }

    private function write(User $user, Server $server, array $params): array
    {
        $path = $params['path'];
        $entry = $this->entry($server, $path);
        $old = $entry ? $this->content($server, $path, $entry) : null;
        if (($old === null ? null : hash('sha256', $old)) !== $params['base']) {
            throw new Refused('The file changed since the user approved this diff. Read it again and ask again.', 409);
        }

        $backup = null;
        if ($old !== null) {
            $backup = '.mcp-backups/' . now()->format('Ymd-His') . "/$path";
            $this->daemon($server)->putContent($backup, $old)->throw();
        }
        $new = Core::fill($server, $user, $params['new']);
        $this->daemon($server)->putContent($path, $new)->throw();
        $written = $this->daemon($server)->getContent($path, self::MAX_FILE);

        return ['written' => "/$path", 'verified' => $written === $new, 'bytes' => strlen($written)] + ($backup ? ['previous_version' => "/$backup"] : []);
    }

    private function move(Server $server, array $params): array
    {
        $this->entry($server, $params['path']) ?? throw new Refused('The file is gone.', 409);
        $this->entry($server, $params['to']) === null || throw new Refused('The new name is taken.', 409);
        $this->daemon($server)->renameFiles('/', [['from' => $params['path'], 'to' => $params['to']]])->throw();

        return ['renamed' => '/' . $params['path'], 'to' => '/' . $params['to'], 'verified' => $this->entry($server, $params['to']) !== null];
    }

    private function delete(Server $server, array $params): array
    {
        $path = $params['path'];
        $this->entry($server, $path) ?? throw new Refused('The file is gone.', 409);

        if (str_starts_with($path, '.mcp-trash/')) {
            $this->daemon($server)->deleteFiles('/', [$path])->throw();

            return ['deleted' => "/$path", 'permanent' => true, 'verified' => $this->entry($server, $path) === null];
        }
        $trash = '.mcp-trash/' . now()->format('Ymd-His') . "/$path";
        $this->daemon($server)->renameFiles('/', [['from' => $path, 'to' => $trash]])->throw();

        return ['deleted' => "/$path", 'recover_from' => "/$trash", 'verified' => $this->entry($server, $path) === null];
    }

    private function list(Server $server, string $path, ?string $search, int $page): array
    {
        if ($search !== null) {
            $found = $this->daemon($server)->search("*$search*", "/$path");
            $names = array_map(fn ($f) => ['path' => '/' . ltrim($f['name'], '/'), 'bytes' => $f['size'] ?? 0] + (($f['directory'] ?? false) ? ['dir' => true] : []), $found);

            return ['matches' => array_slice($names, 0, 50), 'total' => count($names)];
        }
        $entries = $this->directory($server, $path);
        usort($entries, fn ($a, $b) => [!$a['directory'], $a['name']] <=> [!$b['directory'], $b['name']]);

        return [
            'path' => "/$path",
            'total' => count($entries),
            'pages' => max(1, (int) ceil(count($entries) / 50)),
            'entries' => array_map(fn ($e) => $e['directory'] ? ['name' => $e['name'] . '/'] : ['name' => $e['name'], 'bytes' => $e['size'], 'modified' => substr((string) ($e['modified'] ?? ''), 0, 19)] + (($e['symlink'] ?? false) ? ['symlink' => true] : []), array_slice($entries, ($page - 1) * 50, 50)),
        ];
    }

    private function read(Server $server, string $path, int $from, int $count): array
    {
        $entry = $this->entry($server, $path) ?? throw new Refused("No such file: /$path", 404);
        $lines = explode("\n", $this->shown($server, $path, $this->content($server, $path, $entry)));
        $slice = array_slice($lines, $from - 1, $count);
        // Whole lines only, so that next_line never skips one.
        while (count($slice) > 1 && strlen(implode("\n", $slice)) > self::MAX_OUTPUT) {
            array_pop($slice);
        }
        $text = implode("\n", $slice);

        return ['file' => "/$path", 'lines' => count($lines), 'from' => $from, 'content' => mb_strimwidth($text, 0, self::MAX_OUTPUT, "\n… line cut")]
            + ($from - 1 + count($slice) < count($lines) ? ['next_line' => $from + count($slice)] : []);
    }

    /** A *.secret file is nothing but its secret. */
    private function shown(Server $server, string $path, string $content): string
    {
        return $content !== '' && str_ends_with(strtolower($path), '.secret') ? Text::HIDDEN : Core::mask($server, $content);
    }

    /** A path an agent may change: not the root itself. */
    private function target(string $path): string
    {
        return Text::path($path) ?: throw new Refused('The root folder cannot be the target.');
    }

    private function content(Server $server, string $path, array $entry): string
    {
        if ($entry['directory']) {
            throw new Refused("/$path is a folder.");
        }
        if ($entry['symlink'] ?? false) {
            throw new Refused("/$path is a symbolic link: it is not followed.", 403);
        }
        if (preg_match(self::KEY_FILE, $path)) {
            throw new Refused("/$path looks like a key file: it stays closed to agents.", 403);
        }
        if ($entry['size'] > self::MAX_FILE) {
            throw new Refused("/$path is larger than " . (self::MAX_FILE / 1024) . ' KB.');
        }
        $content = $this->daemon($server)->getContent($path, self::MAX_FILE);
        if (str_contains($content, "\0") || !mb_check_encoding($content, 'UTF-8')) {
            throw new Refused("/$path is not a text file.");
        }
        if (str_contains($content, 'PRIVATE KEY-----')) {
            throw new Refused("/$path contains a private key: it stays closed to agents.", 403);
        }

        return $content;
    }

    /** @return ?array<string, mixed> what Wings says about one path */
    private function entry(Server $server, string $path): ?array
    {
        $parent = str_contains($path, '/') ? substr($path, 0, strrpos($path, '/')) : '';
        $name = basename($path);

        try {
            $entries = $this->directory($server, $parent);
        } catch (Refused) {
            return null;
        }

        return collect($entries)->firstWhere('name', $name);
    }

    /** @return array<int, array<string, mixed>> */
    private function directory(Server $server, string $path): array
    {
        try {
            $entries = $this->daemon($server)->getDirectory("/$path");
        } catch (\Illuminate\Http\Client\RequestException $exception) {
            throw new Refused("Folder /$path cannot be listed (does it exist?).", 404);
        }
        if (isset($entries['error'])) {
            throw new Refused("Folder /$path cannot be listed (does it exist?).", 404);
        }

        return $entries;
    }

    private function daemon(Server $server): DaemonFileRepository
    {
        return app(DaemonFileRepository::class)->setServer($server);
    }
}
