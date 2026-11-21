<?php
declare(strict_types=1);

namespace WYSiteIWYG\PluginMembers;

defined('WYSITE_APP') || exit;

use Closure;
use InvalidArgumentException;
use RuntimeException;
use WYSiteIWYG\Plugins\PluginContext;
use WYSiteIWYG\SystemCheck;

/**
 * The dashboard side: the Members page (members, invitations, groups, protected
 * folders) and its actions. The router enforces admin + CSRF + POST on every
 * action; each one ends in a redirect, or returns a page body for the result
 * of a check or a one-time link.
 */
final class Admin
{
    /** @param Closure(): Folders $folders */
    public function __construct(private MembersApi $api, private Closure $folders, private ?Closure $fetchStatus = null)
    {
    }

    /** @return array<string, callable> */
    public function actions(): array
    {
        $names = ['member-create', 'member-save', 'member-approve', 'member-delete', 'member-reset', 'invite-create', 'invite-revoke',
            'group-save', 'group-delete', 'folder-save', 'folder-remove', 'folder-check'];
        $actions = [];
        foreach ($names as $name) {
            $actions[$name] = function (PluginContext $ctx) use ($name) {
                try {
                    return $this->{lcfirst(str_replace(' ', '', ucwords(str_replace('-', ' ', $name))))}($ctx);
                } catch (InvalidArgumentException | RuntimeException $failure) {
                    $ctx->flash('error', $failure->getMessage());
                    $ctx->redirect($ctx->url('members'));
                }
            };
        }

        return $actions;
    }

    // ------------------------------------------------------------ page

    public function render(PluginContext $ctx): string
    {
        $h = static fn(mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $accounts = $this->api->accounts();
        $query = trim((string) ($_GET['q'] ?? ''));
        $status = (string) ($_GET['status'] ?? '');
        $folders = ($this->folders)();

        return View::render('admin', [
            'ctx' => $ctx, 'h' => $h, 'self' => $this,
            'members' => $accounts->search($query, $status),
            'query' => $query, 'status' => $status,
            'pending' => $accounts->count('pending'),
            'groups' => $accounts->groups(),
            'invites' => $accounts->invites(),
            'mode' => (string) $ctx->settings()->get('registration', 'closed'),
            'folders' => $folders->all(),
            'folderObject' => $folders,
            'siteFolders' => $this->siteFolders($ctx),
            'now' => time(),
        ]);
    }

    public function action(PluginContext $ctx, string $name): string
    {
        return $ctx->actionUrl($name);
    }

    /** Absolute (when the origin is known) URL of a public members page. */
    public function publicUrl(PluginContext $ctx, string $path, array $query = []): string
    {
        $origin = rtrim((string) $ctx->app('siteOrigin'), '/');

        return $origin . $this->api->runtime()->baseUrl() . 'members/' . $path . ($query !== [] ? '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) : '');
    }

    /** @return string[] */
    private function siteFolders(PluginContext $ctx): array
    {
        $out = [];
        foreach (scandir($ctx->rootPath()) ?: [] as $entry) {
            if ($entry[0] !== '.' && is_dir($ctx->rootPath() . '/' . $entry) && !is_link($ctx->rootPath() . '/' . $entry) && !in_array($entry, Folders::RESERVED, true)) {
                $out[] = $entry;
            }
        }

        return $out;
    }

    // ------------------------------------------------------------ actions

    private function memberCreate(PluginContext $ctx): never
    {
        $this->api->accounts()->create((string) $this->post('username'), (string) $this->post('password'), [
            'email' => (string) $this->post('email'), 'display_name' => (string) $this->post('display_name'), 'groups' => $this->list('groups'),
        ]);
        $ctx->flash('success', 'Member created.');
        $ctx->redirect($ctx->url('members'));
    }

    private function memberSave(PluginContext $ctx): never
    {
        $member = $this->member();
        $fields = ['status' => (string) $this->post('status', $member->status)];
        if ($member->source === 'local') {
            $fields += ['display_name' => (string) $this->post('display_name', $member->displayName)];
            $this->api->accounts()->setGroups($member->id, $this->list('groups'));
        }
        if ($member->source === 'editor') {
            unset($fields['status']); // editor sign-in follows the editor account
        }
        $this->api->accounts()->update($member->id, $fields);
        $ctx->flash('success', 'Saved ' . $member->username . '.');
        $ctx->redirect($ctx->url('members'));
    }

    private function memberApprove(PluginContext $ctx): never
    {
        $member = $this->member();
        $this->api->accounts()->update($member->id, ['status' => 'active']);
        $ctx->flash('success', $member->username . ' can sign in now.');
        $ctx->redirect($ctx->url('members'));
    }

    private function memberDelete(PluginContext $ctx): never
    {
        $member = $this->member();
        $this->api->accounts()->delete($member->id);
        $ctx->flash('success', 'Deleted ' . $member->username . '.');
        $ctx->redirect($ctx->url('members'));
    }

    private function memberReset(PluginContext $ctx): string
    {
        $member = $this->member();
        $hours = max(1, (int) $ctx->settings()->get('reset_hours', 24));
        $token = $this->api->accounts()->createReset($member->id, $hours);

        return $this->linkPage($ctx, 'Password reset link for ' . $member->username, $this->publicUrl($ctx, 'reset', ['token' => $token]),
            'Send this link to ' . $member->username . '. It works once and expires in ' . $hours . ' hours. Nothing is emailed.');
    }

    private function inviteCreate(PluginContext $ctx): string
    {
        $days = max(1, (int) $ctx->settings()->get('invite_days', 7));
        $token = $this->api->accounts()->createInvite($this->list('groups'), $days, (string) $this->post('note'));

        return $this->linkPage($ctx, 'Invitation link', $this->publicUrl($ctx, 'register', ['invite' => $token]),
            'Send this link to the person you are inviting. It works once and expires in ' . $days . ' days. Nothing is emailed, and it will not be shown again.');
    }

    private function inviteRevoke(PluginContext $ctx): never
    {
        $this->api->accounts()->revokeInvite((int) $this->post('id'));
        $ctx->flash('success', 'Invitation removed.');
        $ctx->redirect($ctx->url('members'));
    }

    private function groupSave(PluginContext $ctx): never
    {
        $this->api->accounts()->saveGroup((string) $this->post('name'), (string) $this->post('label'));
        $ctx->flash('success', 'Group saved.');
        $ctx->redirect($ctx->url('members'));
    }

    private function groupDelete(PluginContext $ctx): never
    {
        $this->api->accounts()->deleteGroup((string) $this->post('name'));
        $ctx->flash('success', 'Group deleted.');
        $ctx->redirect($ctx->url('members'));
    }

    private function folderSave(PluginContext $ctx): string
    {
        $folders = ($this->folders)();
        $folder = $folders->normalize((string) $this->post('folder'));
        $folders->protect($folder, $this->list('groups'), $this->api->accounts()->groupNames());
        $result = $this->check($ctx, $folders, $folder);
        if ($result['status'] === 'pass') {
            $ctx->flash('success', 'The folder "' . $folder . '" is members-only now. ' . $result['detail']);
            $ctx->redirect($ctx->url('members'));
        }

        return View::render('folder-check', ['ctx' => $ctx, 'h' => static fn(mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), 'folder' => $folder, 'result' => $result, 'back' => $ctx->url('members')]);
    }

    private function folderCheck(PluginContext $ctx): string
    {
        $folders = ($this->folders)();
        $folder = $folders->normalize((string) $this->post('folder'));
        if ($folders->groupsOf($folder) === null) {
            throw new InvalidArgumentException('"' . $folder . '" is not a protected folder.');
        }

        return View::render('folder-check', ['ctx' => $ctx, 'h' => static fn(mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), 'folder' => $folder, 'result' => $this->check($ctx, $folders, $folder), 'back' => $ctx->url('members')]);
    }

    private function folderRemove(PluginContext $ctx): never
    {
        ($this->folders)()->unprotect((string) $this->post('folder'));
        $ctx->flash('success', 'The folder is public again.');
        $ctx->redirect($ctx->url('members'));
    }

    /** @return array{status:string, detail:string, nginx:string} */
    private function check(PluginContext $ctx, Folders $folders, string $folder): array
    {
        $origin = rtrim((string) $ctx->app('siteOrigin'), '/');
        if ($origin === '') {
            return ['status' => 'warn', 'detail' => 'The site address is not known here, so the protection could not be checked. Open the folder in a private window to confirm you are sent to the sign-in page.', 'nginx' => Folders::nginxSnippet($folder, $this->api->runtime()->baseUrl())];
        }
        $fetch = $this->fetchStatus ?? static function (string $url) use ($ctx): ?int {
            $check = $ctx->app('systemCheck');
            $check = $check instanceof SystemCheck ? $check : new SystemCheck($ctx->rootPath(), dirname($ctx->storage()->dir(), 2));

            return $check->httpStatus($url);
        };

        return $folders->selfCheck($folder, $origin . rtrim($this->api->runtime()->baseUrl(), '/'), $fetch);
    }

    private function linkPage(PluginContext $ctx, string $title, string $url, string $help): string
    {
        $h = static fn(mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return '<section class="wysite-panel"><div class="wysite-panel__heading"><div><p class="wysite-kicker">Members</p><h2>' . $h($title) . '</h2></div></div>'
            . '<p>' . $h($help) . '</p>'
            . '<p><input type="text" readonly size="70" id="members-link" value="' . $h($url) . '"> <button type="button" class="wysite-button" data-members-copy="members-link">Copy</button></p>'
            . '<p><a class="wysite-button wysite-button--ghost" href="' . $h($ctx->url('members')) . '">Back to Members</a></p></section>';
    }

    // ------------------------------------------------------------ input

    private function post(string $key, mixed $default = ''): mixed
    {
        return $_POST[$key] ?? $default;
    }

    /** @return string[] */
    private function list(string $key): array
    {
        return array_values(array_filter(array_map('strval', (array) ($_POST[$key] ?? [])), static fn(string $v): bool => $v !== ''));
    }

    private function member(): Member
    {
        return $this->api->accounts()->find((int) $this->post('id')) ?? throw new InvalidArgumentException('That member no longer exists.');
    }
}
