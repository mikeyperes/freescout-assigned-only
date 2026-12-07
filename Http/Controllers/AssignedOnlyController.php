<?php

namespace Modules\AssignedOnly\Http\Controllers;

use App\Conversation;
use App\Folder;
use App\Follower;
use App\Mailbox;
use App\User;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\AssignedOnly\Providers\AssignedOnlyServiceProvider;

class AssignedOnlyController extends Controller
{
    public function toggleFollower(Request $request)
    {
        $user = auth()->user();
        if (!$user || !$user->isAdmin()) {
            return response()->json(['msg' => 'Not authorized'], 403);
        }

        $conversation = Conversation::find($request->conversation_id);
        if (!$conversation) {
            return response()->json(['msg' => 'Conversation not found']);
        }

        $targetUser = User::find($request->user_id);
        if (!$targetUser) {
            return response()->json(['msg' => 'User not found']);
        }

        $existing = Follower::where('conversation_id', $conversation->id)
            ->where('user_id', $targetUser->id)
            ->first();

        if ($request->action === 'add') {
            if (!$existing) {
                $follower = new Follower();
                $follower->conversation_id = $conversation->id;
                $follower->user_id = $targetUser->id;
                $follower->added_by_user_id = $user->id;
                $follower->save();
            }
            return response()->json(['status' => 'success']);
        } else {
            if ($existing) {
                $existing->delete();
            }
            return response()->json(['status' => 'success']);
        }
    }

    /**
     * Access Audit: show exactly what a non-admin user can see.
     * Runs the actual query logic as that user — no assumptions.
     */
    public function accessAudit($userId)
    {
        $admin = auth()->user();
        if (!$admin || !$admin->isAdmin()) {
            abort(403);
        }

        $targetUser = User::findOrFail($userId);

        // Check if user has the assigned-only restriction
        $restrictedIds = array_filter(explode(',', config('app.show_only_assigned_conversations') ?? ''));
        $isAssignedOnly = in_array($targetUser->id, $restrictedIds);

        // Get mailboxes this user has access to
        $mailboxes = $targetUser->mailboxesCanView();

        $mailboxData = [];
        foreach ($mailboxes as $mailbox) {
            $data = [
                'mailbox' => $mailbox,
                'folders' => [],
                'watched_count' => 0,
            ];

            // Build the same folder set the user would see
            $folderTypes = [
                Folder::TYPE_UNASSIGNED => 'Unassigned',
                Folder::TYPE_MINE => 'Mine',
                Folder::TYPE_ASSIGNED => 'Assigned',
                Folder::TYPE_STARRED => 'Starred',
                Folder::TYPE_DRAFTS => 'Drafts',
                Folder::TYPE_CLOSED => 'Closed',
                Folder::TYPE_SPAM => 'Spam',
                Folder::TYPE_DELETED => 'Deleted',
            ];

            foreach ($folderTypes as $folderType => $folderName) {
                // Build the actual query this user would see
                $query = Conversation::where('mailbox_id', $mailbox->id)
                    ->where('state', Conversation::STATE_PUBLISHED);

                // Apply folder-type specific conditions
                switch ($folderType) {
                    case Folder::TYPE_UNASSIGNED:
                        $query->where('status', Conversation::STATUS_ACTIVE)
                              ->where('user_id', Conversation::USER_UNASSIGNED);
                        break;
                    case Folder::TYPE_MINE:
                        $query->where('status', Conversation::STATUS_ACTIVE)
                              ->where('user_id', $targetUser->id);
                        break;
                    case Folder::TYPE_ASSIGNED:
                        $query->where('status', Conversation::STATUS_ACTIVE)
                              ->where('user_id', '!=', $targetUser->id)
                              ->where('user_id', '!=', Conversation::USER_UNASSIGNED);
                        break;
                    case Folder::TYPE_STARRED:
                        $query->whereExists(function ($q) use ($targetUser) {
                            $q->select(\DB::raw(1))
                              ->from('conversation_folder')
                              ->whereRaw('conversation_folder.conversation_id = conversations.id')
                              ->where('conversation_folder.folder_id', function ($sq) use ($targetUser) {
                                  // Find the starred folder for this user
                                  $sq->select('id')
                                     ->from('folders')
                                     ->where('type', Folder::TYPE_STARRED)
                                     ->where('user_id', $targetUser->id)
                                     ->limit(1);
                              });
                        });
                        break;
                    case Folder::TYPE_DRAFTS:
                        $query->where('state', Conversation::STATE_DRAFT);
                        // Re-set the STATE_PUBLISHED filter for drafts
                        $query = Conversation::where('mailbox_id', $mailbox->id)
                            ->where('state', Conversation::STATE_DRAFT);
                        break;
                    case Folder::TYPE_CLOSED:
                        $query->where('status', Conversation::STATUS_CLOSED);
                        break;
                    case Folder::TYPE_SPAM:
                        $query->where('status', Conversation::STATUS_SPAM);
                        break;
                    case Folder::TYPE_DELETED:
                        $query = Conversation::where('mailbox_id', $mailbox->id)
                            ->where('state', Conversation::STATE_DELETED);
                        break;
                }

                // Apply assigned-only filter if the user is restricted
                if ($isAssignedOnly && !in_array($folderType, [Folder::TYPE_DRAFTS])) {
                    // For restricted users, they can only see conversations assigned to them
                    // Except for Mine folder (already filtered by user_id)
                    // and Watching folder (handled separately)
                    if ($folderType == Folder::TYPE_UNASSIGNED || $folderType == Folder::TYPE_ASSIGNED) {
                        // They cannot see these folders at all
                        $count = 0;
                        $samples = collect();
                    } else {
                        $query->where('conversations.user_id', $targetUser->id);
                        $count = $query->count();
                        $samples = $query->orderBy('last_reply_at', 'desc')->limit(5)->get();
                    }
                } else {
                    $count = $query->count();
                    $samples = $query->orderBy('last_reply_at', 'desc')->limit(5)->get();
                }

                $data['folders'][] = [
                    'name'    => $folderName,
                    'type'    => $folderType,
                    'count'   => $count,
                    'samples' => $samples,
                    'hidden'  => $isAssignedOnly && in_array($folderType, [Folder::TYPE_UNASSIGNED, Folder::TYPE_ASSIGNED]),
                ];
            }

            // Watching: conversations this user follows in this mailbox
            $watchedIds = Follower::where('user_id', $targetUser->id)
                ->pluck('conversation_id')
                ->toArray();

            if (!empty($watchedIds)) {
                $watchedInMailbox = Conversation::whereIn('id', $watchedIds)
                    ->where('mailbox_id', $mailbox->id)
                    ->where('state', Conversation::STATE_PUBLISHED)
                    ->count();
                $watchedSamples = Conversation::whereIn('id', $watchedIds)
                    ->where('mailbox_id', $mailbox->id)
                    ->where('state', Conversation::STATE_PUBLISHED)
                    ->orderBy('last_reply_at', 'desc')
                    ->limit(5)
                    ->get();
            } else {
                $watchedInMailbox = 0;
                $watchedSamples = collect();
            }

            $data['watched_count'] = $watchedInMailbox;
            $data['watched_samples'] = $watchedSamples;

            $mailboxData[] = $data;
        }

        // Total stats
        $totalAssigned = Conversation::where('user_id', $targetUser->id)
            ->where('state', Conversation::STATE_PUBLISHED)
            ->count();
        $totalWatched = Follower::where('user_id', $targetUser->id)->count();

        // Users list for sidebar dropdown
        $users = User::nonDeleted()->get();

        return view('assignedonly::access_audit', [
            'user'           => $targetUser,
            'users'          => $users,
            'isAssignedOnly' => $isAssignedOnly,
            'mailboxData'    => $mailboxData,
            'totalAssigned'  => $totalAssigned,
            'totalWatched'   => $totalWatched,
        ]);
    }
}
