<?php

namespace Modules\AssignedOnly\Providers;

use App\Conversation;
use App\Folder;
use App\Follower;
use App\User;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\DB;

class AssignedOnlyServiceProvider extends ServiceProvider
{
    const PERM_ASSIGNED_ONLY = 100;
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

        // ── Permissions integration ──────────────────────────────────

        \Eventy::addFilter('user_permissions.list', function ($permissions) {
            $permissions[] = self::PERM_ASSIGNED_ONLY;
            return $permissions;
        });

        \Eventy::addFilter('user_permissions.name', function ($name, $permission) {
            if ($permission == self::PERM_ASSIGNED_ONLY) {
                return __('User can only see conversations assigned to them or that they watch');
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

        // Folder listing for restricted users: only assigned (watched are in Watching folder now).
        \Eventy::addFilter('folder.only_assigned_condition', function ($applied, $query, $userId) {
            if ($applied) {
                return $applied;
            }
            $query->where('user_id', '=', $userId);
            return true;
        }, 20, 3);

        // Folder counts for restricted users.
        \Eventy::addFilter('folder.count', function ($count, $folder, $counter, $folders) {
            if (\Helper::isConsole()) {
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

            // Only count conversations assigned to this user.
            $query = Conversation::where('mailbox_id', $folder->mailbox_id)
                ->where('user_id', $user->id);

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

        // ── JavaScript (registered via proper hook to respect CSP) ──

        \Eventy::addAction('javascript', function () {
            ?>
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
                if (!empty($perms[self::PERM_ASSIGNED_ONLY])) {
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
