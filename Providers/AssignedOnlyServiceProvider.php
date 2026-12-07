<?php

namespace Modules\AssignedOnly\Providers;

use App\Conversation;
use App\Folder;
use App\Follower;
use App\Mailbox;
use App\User;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\DB;

class AssignedOnlyServiceProvider extends ServiceProvider
{
    const PERM_ASSIGNED_ONLY = 100;
    const PERM_SEE_ALL = 101;
    const TYPE_WATCHING = 42;

    /**
     * Find or create the Watching folder for a user + mailbox.
     */
    private function getWatchingFolder($mailboxId, $userId)
    {
        $folder = Folder::where('mailbox_id', $mailboxId)
            ->where('user_id', $userId)
            ->where('type', self::TYPE_WATCHING)
            ->first();

        if (!$folder) {
            $folder = new Folder();
            $folder->mailbox_id = $mailboxId;
            $folder->user_id = $userId;
            $folder->type = self::TYPE_WATCHING;
            $folder->active_count = 0;
            $folder->total_count = 0;
            $folder->save();
        }

        return $folder;
    }

    /**
     * Insert the Watching folder after Assigned in a collection.
     */
    private function insertWatchingFolder($folders, $watchingFolder)
    {
        $result = collect();
        $inserted = false;
        foreach ($folders as $f) {
            $result->push($f);
            if ($f->type == Folder::TYPE_ASSIGNED && !$inserted) {
                $result->push($watchingFolder);
                $inserted = true;
            }
        }
        if (!$inserted) {
            $result->push($watchingFolder);
        }
        return $result;
    }

    public function boot()
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
        $this->loadRoutesFrom(__DIR__.'/../Http/routes.php');
        $this->loadViewsFrom(__DIR__.'/../Resources/views', 'assignedonly');

        // ── Permissions integration ──────────────────────────────────

        \Eventy::addFilter('user_permissions.list', function ($permissions) {
            $permissions[] = self::PERM_ASSIGNED_ONLY;
            $permissions[] = self::PERM_SEE_ALL;
            return $permissions;
        });

        \Eventy::addFilter('user_permissions.name', function ($name, $permission) {
            if ($permission == self::PERM_ASSIGNED_ONLY) {
                return __('User can only see conversations assigned to them or that they watch');
            }
            if ($permission == self::PERM_SEE_ALL) {
                return __('UNRESTRICTED — Can see ALL conversations in their mailboxes (overrides assigned-only restriction)');
            }
            return $name;
        }, 20, 2);

        // Auto-enable for new non-admin users.
        \Eventy::addFilter('user.create_save', function ($user, $request) {
            if ($user->role != User::ROLE_ADMIN) {
                $perms = $user->permissions ?: [];
                $perms[self::PERM_ASSIGNED_ONLY] = 1;
                $user->permissions = $perms;
            }
            return $user;
        }, 20, 2);

        // ── Watching folder in sidebar ───────────────────────────────

        // Add Watching folder to sidebar (personal per user).
        \Eventy::addFilter('mailbox.folders', function ($folders, $mailbox) {
            $user = auth()->user();
            if (!$user) {
                return $folders;
            }
            return $this->insertWatchingFolder($folders, $this->getWatchingFolder($mailbox->id, $user->id));
        }, 20, 2);

        // Add Watching folder to dashboard.
        \Eventy::addFilter('mailbox.main_folders', function ($mainFolders, $mailbox) {
            $user = auth()->user();
            if (!$user || !empty($mainFolders)) {
                return $mainFolders;
            }

            // Reproduce the default main folders query, then add Watching.
            $folders = $mailbox->folders()
                ->where(function ($query) use ($user) {
                    $query->whereIn('type', [Folder::TYPE_UNASSIGNED, Folder::TYPE_ASSIGNED, Folder::TYPE_DRAFTS])
                        ->orWhere(function ($q) use ($user) {
                            $q->where('type', Folder::TYPE_MINE)->where('user_id', $user->id);
                        })
                        ->orWhere(function ($q) use ($user) {
                            $q->where('type', Folder::TYPE_STARRED)->where('user_id', $user->id);
                        });
                })
                ->orderBy('type')
                ->get();

            return $this->insertWatchingFolder($folders, $this->getWatchingFolder($mailbox->id, $user->id));
        }, 20, 2);

        // Folder name.
        \Eventy::addFilter('folder.type_name', function ($name, $folder) {
            if ($folder->type == self::TYPE_WATCHING) {
                return __('Watching');
            }
            return $name;
        }, 20, 2);

        // Folder icon.
        \Eventy::addFilter('folder.type_icon', function ($icon, $folder) {
            if ($folder->type == self::TYPE_WATCHING) {
                return 'eye-open';
            }
            return $icon;
        }, 20, 2);

        // Watching folder conversation query.
        \Eventy::addFilter('folder.conversations_query', function ($query, $folder, $userId) {
            if ($folder->type != self::TYPE_WATCHING) {
                return $query;
            }

            $watchedIds = Follower::where('user_id', $userId)
                ->pluck('conversation_id')
                ->toArray();

            if (empty($watchedIds)) {
                return Conversation::where('id', 0); // empty result
            }

            return Conversation::whereIn('id', $watchedIds)
                ->where('state', Conversation::STATE_PUBLISHED)
                ->where('mailbox_id', $folder->mailbox_id);
        }, 20, 3);

        // Watching folder sort order.
        \Eventy::addFilter('folder.conversations_order_by', function ($orderBy, $type) {
            if ($type == self::TYPE_WATCHING) {
                return [['status' => 'asc'], ['last_reply_at' => 'desc']];
            }
            return $orderBy;
        }, 20, 2);

        // Skip default counter update for Watching folder.
        \Eventy::addFilter('folder.update_counters', function ($shouldSkip, $folder) {
            if ($folder->type == self::TYPE_WATCHING) {
                return true;
            }
            return $shouldSkip;
        }, 20, 2);

        // ── Visibility: let watchers (followers) see the ticket ──────

        // Single conversation access check.
        \Eventy::addFilter('conversation.is_user_assignee', function ($isAssignee, $conversation, $userId) {
            if ($isAssignee) {
                return true;
            }
            return Follower::where('conversation_id', $conversation->id)
                ->where('user_id', $userId)
                ->exists();
        }, 20, 3);

        // Native folder listing for restricted users: assigned and watched conversations.
        // Agents use Mine as their primary work queue, so watchers must be included
        // here as well as in the optional Watching folder.
        \Eventy::addFilter('folder.only_assigned_condition', function ($applied, $query, $userId) {
            if ($applied) {
                return $applied;
            }
            $query->where(function ($scope) use ($userId) {
                $scope->where('conversations.user_id', '=', $userId)
                    ->orWhereExists(function ($followerQuery) use ($userId) {
                        $followerQuery->select(DB::raw(1))
                            ->from('followers')
                            ->whereColumn('followers.conversation_id', 'conversations.id')
                            ->where('followers.user_id', $userId);
                    });
            });
            return true;
        }, 20, 3);

        // FreeScout's final subscription guard removes every assigned-only user
        // who is not the primary assignee. Re-add explicit followers for the
        // followed-conversation event after that guard has run.
        \Eventy::addFilter('subscription.users_to_notify', function ($usersToNotify, $eventType, $events, $thread) {
            if (!in_array(\App\Subscription::EVENT_FOLLOWED_CONVERSATION_UPDATED, $events, true)) {
                return $usersToNotify;
            }

            $conversation = $thread->conversation;
            if (!$conversation) {
                return $usersToNotify;
            }

            $followers = User::query()
                ->whereIn('id', Follower::where('conversation_id', $conversation->id)->pluck('user_id'))
                ->where('status', User::STATUS_ACTIVE)
                ->get();

            if ($followers->isEmpty()) {
                return $usersToNotify;
            }

            $subscriptions = \App\Subscription::whereIn('user_id', $followers->pluck('id'))
                ->where('event', \App\Subscription::EVENT_FOLLOWED_CONVERSATION_UPDATED)
                ->whereIn('medium', \App\Subscription::$mediums)
                ->get()
                ->groupBy('medium');

            foreach ($subscriptions as $medium => $mediumSubscriptions) {
                $existing = collect($usersToNotify[$medium] ?? []);
                $watchers = $followers->whereIn('id', $mediumSubscriptions->pluck('user_id'));
                $usersToNotify[$medium] = $existing
                    ->merge($watchers)
                    ->unique('id')
                    ->values()
                    ->all();
            }

            return $usersToNotify;
        }, 20, 4);

        // Folder counts for restricted users.
        \Eventy::addFilter('folder.count', function ($count, $folder, $counter, $folders) {
            if (\Helper::isConsole() && !auth()->user()) {
                return $count;
            }
            $user = auth()->user();
            if (!$user) {
                return $count;
            }

            // Watching folder: count for any user.
            if ($folder->type == self::TYPE_WATCHING) {
                $watchedIds = Follower::where('user_id', $user->id)
                    ->pluck('conversation_id')
                    ->toArray();

                if (empty($watchedIds)) {
                    return 0;
                }

                return Conversation::whereIn('id', $watchedIds)
                    ->where('state', Conversation::STATE_PUBLISHED)
                    ->where('mailbox_id', $folder->mailbox_id)
                    ->count();
            }

            // Mine is the restricted agent's primary work queue.
            if ($folder->type == Folder::TYPE_MINE && $user->canSeeOnlyAssignedConversations()) {
                return Conversation::where('mailbox_id', $folder->mailbox_id)
                    ->where('state', Conversation::STATE_PUBLISHED)
                    ->whereIn('status', [Conversation::STATUS_ACTIVE, Conversation::STATUS_PENDING])
                    ->where(function ($scope) use ($user) {
                        $scope->where('conversations.user_id', $user->id)
                            ->orWhereExists(function ($followerQuery) use ($user) {
                                $followerQuery->select(DB::raw(1))
                                    ->from('followers')
                                    ->whereColumn('followers.conversation_id', 'conversations.id')
                                    ->where('followers.user_id', $user->id);
                            });
                    })
                    ->count();
            }

            // Rest is for restricted users only.
            if (!$user->canSeeOnlyAssignedConversations()) {
                return $count;
            }

            if ($folder->type == Folder::TYPE_UNASSIGNED || $folder->type == Folder::TYPE_ASSIGNED) {
                return 0;
            }

            if (!in_array($folder->type, [
                Folder::TYPE_CLOSED,
                Folder::TYPE_SPAM, Folder::TYPE_DELETED,
            ])) {
                return $count;
            }

            // Count conversations assigned to or watched by this user.
            $query = Conversation::where('mailbox_id', $folder->mailbox_id)
                ->where(function ($scope) use ($user) {
                    $scope->where('conversations.user_id', $user->id)
                        ->orWhereExists(function ($followerQuery) use ($user) {
                            $followerQuery->select(DB::raw(1))
                                ->from('followers')
                                ->whereColumn('followers.conversation_id', 'conversations.id')
                                ->where('followers.user_id', $user->id);
                        });
                });

            if ($folder->type == Folder::TYPE_CLOSED) {
                $query->where('state', Conversation::STATE_PUBLISHED)
                      ->where('status', Conversation::STATUS_CLOSED);
            } elseif ($folder->type == Folder::TYPE_SPAM) {
                $query->where('state', Conversation::STATE_PUBLISHED)
                      ->where('status', Conversation::STATUS_SPAM);
            } elseif ($folder->type == Folder::TYPE_DELETED) {
                $query->where('state', Conversation::STATE_DELETED);
            }

            return $query->count();
        }, 20, 4);

        // ── Display watchers on the ticket view (own row) ──────────

        \Eventy::addAction('conversation.after_subject', function ($conversation, $mailbox) {
            $authUser = auth()->user();
            if (!$authUser) {
                return;
            }

            $followers = Follower::where('conversation_id', $conversation->id)
                ->pluck('user_id')
                ->toArray();

            if (empty($followers)) {
                return;
            }

            $watchers = User::whereIn('id', $followers)->get(['id', 'first_name', 'last_name']);

            echo '<div class="ao-watchers-row" style="margin-top:4px;clear:both;">';
            echo '<i class="glyphicon glyphicon-eye-open" style="color:#aaa;margin-right:4px;font-size:12px;"></i>';
            echo '<span style="color:#999;font-size:12px;margin-right:4px;">' . __('Watchers') . ':</span>';
            foreach ($watchers as $i => $w) {
                if ($i > 0) {
                    echo '<span style="color:#ccc;font-size:12px;">, </span>';
                }
                echo '<span style="font-size:12px;color:#666;">' . e($w->getFullName()) . '</span>';
            }
            echo '</div>';
        }, 20, 2);

        // ── Admin UI: manage watchers on a ticket (dropdown) ──────

        \Eventy::addAction('conversation.append_action_buttons', function ($conversation, $mailbox) {
            $authUser = auth()->user();
            if (!$authUser || !$authUser->isAdmin()) {
                return;
            }

            $followerIds = Follower::where('conversation_id', $conversation->id)
                ->pluck('user_id')
                ->toArray();

            $users = User::nonDeleted()
                ->where('role', User::ROLE_USER)
                ->orderBy('first_name')
                ->get(['id', 'first_name', 'last_name']);

            echo '<li class="divider"></li>';
            echo '<li class="dropdown-header"><strong>' . __('Watchers') . '</strong></li>';

            foreach ($users as $u) {
                $isWatching = in_array($u->id, $followerIds);
                $icon = $isWatching ? 'glyphicon-eye-open' : 'glyphicon-eye-close';
                $action = $isWatching ? 'remove' : 'add';

                echo '<li><a href="#" class="ao-toggle-watcher" '
                    . 'data-cid="' . $conversation->id . '" '
                    . 'data-uid="' . $u->id . '" '
                    . 'data-action="' . $action . '">'
                    . '<i class="glyphicon ' . $icon . '"></i> '
                    . e($u->getFullName());
                if ($isWatching) {
                    echo ' <small>(' . __('watching') . ')</small>';
                }
                echo '</a></li>';
            }
        }, 20, 2);

        // ── Access Audit sidebar link on user profile ──────────────

        \Eventy::addAction('user.profile.menu.after_profile', function ($user) {
            $admin = auth()->user();
            if (!$admin || !$admin->isAdmin()) {
                return;
            }
            $active = request()->is('*/access-audit/*') ? 'class="active"' : '';
            echo '<li ' . $active . '><a href="' . url('/assignedonly/access-audit/' . $user->id) . '">'
                . '<i class="glyphicon glyphicon-eye-open"></i> ' . __('Access Audit')
                . '</a></li>';
        }, 20, 1);

        // ── JavaScript (registered via proper hook to respect CSP) ──

        \Eventy::addAction('javascript', function () {
            $admin = auth()->user();
            // Build unrestricted users alert for /users page
            $unrestrictedAlert = '';
            if ($admin && $admin->isAdmin()) {
                $restrictedIds = array_filter(explode(',', config('app.show_only_assigned_conversations') ?? ''));
                $nonAdminUsers = User::where('role', User::ROLE_USER)->get(['id', 'first_name', 'last_name']);
                $unrestricted = [];
                foreach ($nonAdminUsers as $u) {
                    if (!in_array($u->id, $restrictedIds)) {
                        $unrestricted[] = e($u->getFullName());
                    }
                }
                if (!empty($unrestricted)) {
                    $names = implode(', ', $unrestricted);
                    $unrestrictedAlert = '<div class="alert alert-danger" style="margin-top:20px;border:2px solid #d9534f;padding:15px;font-size:14px;">'
                        . '<i class="glyphicon glyphicon-exclamation-sign" style="margin-right:8px;font-size:18px;"></i>'
                        . '<strong>SECURITY WARNING:</strong> The following non-admin users can see ALL conversations in their mailboxes '
                        . '(not restricted to assigned/watching only):<br><br>'
                        . '<strong style="color:#d9534f;">' . $names . '</strong><br><br>'
                        . '<small>Go to each user\'s <strong>Permissions</strong> page and enable '
                        . '"User can only see conversations assigned to them or that they watch".</small>'
                        . '</div>';
                }
            }
            ?>
            // Style the "UNRESTRICTED" permission label in red
            var $seeAllLabel = $('label[for="user_permission_101"]');
            if ($seeAllLabel.length) {
                $seeAllLabel.find('span').css({
                    'color': '#d9534f',
                    'font-weight': '700',
                    'font-size': '14px'
                });
                $seeAllLabel.closest('.control-group').css({
                    'background': '#fef2f2',
                    'border': '2px solid #fecaca',
                    'border-radius': '6px',
                    'padding': '10px 14px',
                    'margin-top': '12px'
                });
            }

            if (!window._aoBound) {
                window._aoBound = true;
                $(document).on('click', '.ao-toggle-watcher', function(e) {
                    e.preventDefault();
                    e.stopPropagation();
                    var $a = $(this);
                    var $icon = $a.find('.glyphicon');
                    $icon.removeClass('glyphicon-eye-open glyphicon-eye-close').addClass('glyphicon-refresh');
                    $.ajax({
                        url: '<?php echo url("/assignedonly/toggle-follower"); ?>',
                        type: 'POST',
                        data: {
                            conversation_id: $a.data('cid'),
                            user_id: $a.data('uid'),
                            action: $a.data('action'),
                            _token: $('meta[name="csrf-token"]').attr('content')
                        },
                        success: function(r) {
                            if (r.status === 'success') {
                                location.reload();
                            } else {
                                alert(r.msg || 'Error');
                                $icon.removeClass('glyphicon-refresh').addClass('glyphicon-eye-close');
                            }
                        },
                        error: function(xhr) {
                            alert('Error toggling watcher: ' + (xhr.responseJSON ? xhr.responseJSON.msg : 'Server error'));
                            $icon.removeClass('glyphicon-refresh').addClass('glyphicon-eye-close');
                        }
                    });
                });

                // Inject security alert on /users page
                <?php if (!empty($unrestrictedAlert)): ?>
                if ($('#users-list').length) {
                    $('#users-list').after(<?php echo json_encode($unrestrictedAlert); ?>);
                }
                <?php endif; ?>
            }
            <?php
        });
    }

    public function register()
    {
        try {
            $users = DB::table('users')
                ->where('role', User::ROLE_USER)
                ->whereNotNull('permissions')
                ->get(['id', 'permissions']);

            $ids = [];
            foreach ($users as $user) {
                $perms = json_decode($user->permissions, true);
                // Restrict unless they have the explicit "see all" override
                if (!empty($perms[self::PERM_ASSIGNED_ONLY]) && empty($perms[self::PERM_SEE_ALL])) {
                    $ids[] = $user->id;
                }
            }

            if ($ids) {
                config(['app.show_only_assigned_conversations' => implode(',', $ids)]);
            }
        } catch (\Exception $e) {
            // Silently fail during migrations or fresh installs.
        }
    }
}
