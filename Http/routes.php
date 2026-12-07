<?php

Route::group(['middleware' => ['web', 'auth']], function () {
    Route::post('/assignedonly/toggle-follower', 'Modules\AssignedOnly\Http\Controllers\AssignedOnlyController@toggleFollower');
    Route::get('/assignedonly/access-audit/{user_id}', 'Modules\AssignedOnly\Http\Controllers\AssignedOnlyController@accessAudit')
        ->name('assignedonly.access_audit');
});
