@extends('layouts.app')

@section('title_full', __('Access Audit') . ' - ' . $user->getFullName())

@section('sidebar')
    @include('partials/sidebar_menu_toggle')
    @include('users/sidebar_menu')
@endsection

@php
    $flagKeywords = ['billing', 'invoice', 'payment', 'admin', 'credential', 'password', 'bank', 'wire', 'refund', 'charge', 'subscription', 'credit card', 'paypal', 'stripe', 'quote'];

    function highlightFlags($text, $keywords) {
        $escaped = e($text);
        foreach ($keywords as $kw) {
            $escaped = preg_replace('/(' . preg_quote($kw, '/') . ')/i',
                '<span style="background:#ffe0e0;color:#c0392b;font-weight:700;padding:1px 3px;border-radius:2px;">$1</span>',
                $escaped
            );
        }
        return $escaped;
    }
@endphp

@section('content')
    <div class="section-heading">
        {{ __('Access Audit') }}: {{ $user->getFullName() }}
        <small style="color:#999;">({{ $user->email }})</small>
    </div>

    <div class="container form-container">
        <div class="row">
            <div class="col-xs-12">

                {{-- Status Banner --}}
                @if($isAssignedOnly)
                    <div class="alert alert-success" style="border: 2px solid #5cb85c; padding: 15px; margin-bottom: 20px;">
                        <i class="glyphicon glyphicon-ok-sign" style="font-size: 18px; margin-right: 8px;"></i>
                        <strong>RESTRICTED</strong> — Can only see conversations <strong>assigned to them</strong> or that they <strong>watch</strong>.
                    </div>
                @else
                    <div class="alert alert-danger" style="border: 2px solid #d9534f; padding: 15px; margin-bottom: 20px;">
                        <i class="glyphicon glyphicon-exclamation-sign" style="font-size: 18px; margin-right: 8px;"></i>
                        <strong>NOT RESTRICTED</strong> — This user can see <strong>ALL conversations</strong> in their mailboxes.
                        <a href="{{ route('users.permissions', ['id' => $user->id]) }}" class="btn btn-danger btn-sm" style="margin-left:10px;">
                            <i class="glyphicon glyphicon-lock"></i> Fix: Go to Permissions
                        </a>
                    </div>
                @endif

                {{-- Summary --}}
                <div style="display:flex;gap:15px;margin-bottom:20px;flex-wrap:wrap;">
                    <div style="background:#f9f9f9;border:1px solid #ddd;border-radius:4px;padding:12px 18px;flex:1;min-width:150px;text-align:center;">
                        <div style="font-size:24px;font-weight:700;">{{ count($mailboxData) }}</div>
                        <div style="font-size:12px;color:#999;">Mailboxes</div>
                    </div>
                    <div style="background:#f9f9f9;border:1px solid #ddd;border-radius:4px;padding:12px 18px;flex:1;min-width:150px;text-align:center;">
                        <div style="font-size:24px;font-weight:700;">{{ $totalAssigned }}</div>
                        <div style="font-size:12px;color:#999;">Assigned</div>
                    </div>
                    <div style="background:#f0f7ff;border:1px solid #b8daff;border-radius:4px;padding:12px 18px;flex:1;min-width:150px;text-align:center;">
                        <div style="font-size:24px;font-weight:700;">{{ $totalWatched }}</div>
                        <div style="font-size:12px;color:#999;">Watching</div>
                    </div>
                    <div style="background:{{ $isAssignedOnly ? '#eafbea' : '#fdeaea' }};border:1px solid {{ $isAssignedOnly ? '#5cb85c' : '#d9534f' }};border-radius:4px;padding:12px 18px;flex:1;min-width:150px;text-align:center;">
                        <div style="font-size:14px;font-weight:700;color:{{ $isAssignedOnly ? '#3c763d' : '#a94442' }};">{{ $isAssignedOnly ? 'RESTRICTED' : 'UNRESTRICTED' }}</div>
                        <div style="font-size:12px;color:#999;">Permission</div>
                    </div>
                </div>

                {{-- Per-Mailbox --}}
                @if(count($mailboxData) === 0)
                    <div class="alert alert-warning">
                        <i class="glyphicon glyphicon-info-sign"></i> This user has no mailbox access.
                    </div>
                @endif

                @foreach($mailboxData as $mData)
                    @php
                        $assignedFolder = collect($mData['folders'])->firstWhere('type', \App\Folder::TYPE_MINE);
                        $assignedConvs = $assignedFolder ? $assignedFolder['samples'] : collect();
                        $assignedCount = $assignedFolder ? $assignedFolder['count'] : 0;
                        $watchedConvs = $mData['watched_samples'] ?? collect();
                        $watchedCount = $mData['watched_count'] ?? 0;
                    @endphp
                    <div class="panel panel-default">
                        <div class="panel-heading" style="cursor:pointer;" data-toggle="collapse" data-target="#audit-mb-{{ $mData['mailbox']->id }}">
                            <h4 class="panel-title" style="font-size:14px;margin:0;">
                                <i class="glyphicon glyphicon-envelope"></i>
                                {{ $mData['mailbox']->name }}
                                <small style="color:#999;">({{ $mData['mailbox']->email }})</small>
                                <span class="pull-right">
                                    <span class="label label-default">{{ $assignedCount }} assigned</span>
                                    <span class="label label-info">{{ $watchedCount }} watching</span>
                                </span>
                            </h4>
                        </div>
                        <div id="audit-mb-{{ $mData['mailbox']->id }}" class="panel-collapse collapse in">
                            <div class="panel-body" style="padding:0;">

                                {{-- Assigned --}}
                                <div style="padding:10px 15px;border-bottom:1px solid #ddd;background:#fcfcfc;">
                                    <strong><i class="glyphicon glyphicon-hand-right" style="color:#337ab7;"></i> Assigned to {{ $user->first_name }}</strong>
                                    <span class="label label-default" style="margin-left:6px;">{{ $assignedCount }}</span>
                                </div>
                                @if($assignedConvs->count() > 0)
                                    <table class="table table-condensed" style="margin:0;font-size:12px;">
                                        @foreach($assignedConvs as $conv)
                                            <tr>
                                                <td style="width:60px;"><a href="{{ route('conversations.view', ['id' => $conv->id]) }}">#{{ $conv->number }}</a></td>
                                                <td>{!! highlightFlags(\Illuminate\Support\Str::limit($conv->subject, 80), $flagKeywords) !!}</td>
                                                <td style="width:140px;color:#999;font-size:11px;white-space:nowrap;">{{ $conv->customer_email }}</td>
                                                <td style="width:90px;color:#999;font-size:11px;white-space:nowrap;">{{ $conv->last_reply_at ? \Carbon\Carbon::parse($conv->last_reply_at)->format('M j, g:ia') : '—' }}</td>
                                            </tr>
                                        @endforeach
                                    </table>
                                    @if($assignedCount > 5)
                                        <div style="padding:4px 15px 8px;font-size:11px;color:#999;">... and {{ $assignedCount - 5 }} more</div>
                                    @endif
                                @else
                                    <div style="padding:8px 15px;font-size:12px;color:#999;">No assigned conversations</div>
                                @endif

                                {{-- Watching --}}
                                <div style="padding:10px 15px;border-top:2px solid #ddd;border-bottom:1px solid #ddd;background:#f0f7ff;">
                                    <strong><i class="glyphicon glyphicon-eye-open" style="color:#0088cc;"></i> Watching</strong>
                                    <span class="label label-info" style="margin-left:6px;">{{ $watchedCount }}</span>
                                </div>
                                @if($watchedConvs->count() > 0)
                                    <table class="table table-condensed" style="margin:0;font-size:12px;">
                                        @foreach($watchedConvs as $conv)
                                            <tr style="background:#f8fbff;">
                                                <td style="width:60px;"><a href="{{ route('conversations.view', ['id' => $conv->id]) }}">#{{ $conv->number }}</a></td>
                                                <td>{!! highlightFlags(\Illuminate\Support\Str::limit($conv->subject, 80), $flagKeywords) !!}</td>
                                                <td style="width:140px;color:#999;font-size:11px;white-space:nowrap;">{{ $conv->customer_email }}</td>
                                                <td style="width:90px;color:#999;font-size:11px;white-space:nowrap;">{{ $conv->last_reply_at ? \Carbon\Carbon::parse($conv->last_reply_at)->format('M j, g:ia') : '—' }}</td>
                                            </tr>
                                        @endforeach
                                    </table>
                                    @if($watchedCount > 5)
                                        <div style="padding:4px 15px 8px;font-size:11px;color:#999;">... and {{ $watchedCount - 5 }} more</div>
                                    @endif
                                @else
                                    <div style="padding:8px 15px 12px;font-size:12px;color:#999;">Not watching any conversations</div>
                                @endif

                            </div>
                        </div>
                    </div>
                @endforeach

            </div>
        </div>
    </div>
@endsection
