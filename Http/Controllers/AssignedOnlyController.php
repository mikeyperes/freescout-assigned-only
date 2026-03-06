<?php

namespace Modules\AssignedOnly\Http\Controllers;

use App\Conversation;
use App\Follower;
use App\User;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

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
}
