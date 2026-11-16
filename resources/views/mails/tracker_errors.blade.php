@extends('mails.layout', ['title' => 'Tracker problems report', 'preheader' => $preheader ?? '', 'accent' => 'dc2626', 'accentDark' => 'b91c1c'])

@section('content')
    <h1 class="h1" style="margin:0 0 6px 0; font-family:Arial,Helvetica,sans-serif; font-size:24px; line-height:30px; font-weight:bold; color:#0f172a;">Tracker problems report</h1>
    <p style="margin:0 0 20px 0; font-size:14px; color:#64748b;">{{ $range }}</p>

    <p style="margin:0 0 18px 0; font-size:15px; line-height:23px; color:#334155;">
        <strong>{{ $users }}</strong> {{ $users === 1 ? 'person' : 'people' }} had trouble with the desktop tracker:
        <strong>{{ $problems }}</strong> different {{ $problems === 1 ? 'problem' : 'problems' }}, seen <strong>{{ $occurrences }}</strong> {{ $occurrences === 1 ? 'time' : 'times' }} in total.
        The attached file has the full detail (including technical traces).
    </p>

    {{-- What kind of problems --}}
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 22px 0; border:1px solid #e5e7eb; border-radius:8px;">
        @foreach($byCat as $key => $n)
            <tr>
                <td style="padding:9px 14px; font-size:14px; color:#0f172a; border-bottom:1px solid #f1f5f9;">
                    <strong>{{ $categories[$key][0] ?? $key }}</strong><br>
                    <span style="font-size:12px; color:#64748b;">{{ $categories[$key][1] ?? '' }}</span>
                </td>
                <td align="right" style="padding:9px 14px; font-size:15px; font-weight:bold; color:#b91c1c; border-bottom:1px solid #f1f5f9; white-space:nowrap;">{{ $n }}&times;</td>
            </tr>
        @endforeach
    </table>

    {{-- Who --}}
    @foreach($people as $p)
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 16px 0; border:1px solid #e5e7eb; border-radius:8px;">
            <tr>
                <td style="padding:12px 14px; background-color:#f8fafc; border-bottom:1px solid #e5e7eb; border-radius:8px 8px 0 0;">
                    <span style="font-size:15px; font-weight:bold; color:#0f172a;">{{ $p['name'] }}</span>
                    <span style="font-size:12px; color:#64748b;"> &middot; #{{ $p['user_id'] }} &middot; {{ $p['email'] }}</span><br>
                    <span style="font-size:12px; color:#64748b;">{{ $p['date'] }} &middot; v{{ $p['version'] ?: '?' }} &middot; {{ $p['os'] ?: 'unknown system' }}@if($p['updated']) &middot; <strong>updated since last report</strong>@endif</span>
                </td>
            </tr>
            @foreach(array_slice($p['events'], 0, 6) as $e)
                <tr>
                    <td style="padding:9px 14px; border-bottom:1px solid #f1f5f9; font-size:13px; line-height:19px; color:#334155;">
                        <span style="display:inline-block; padding:1px 7px; border-radius:10px; font-size:11px; font-weight:bold; {{ ($e['level'] ?? '') === 'error' ? 'background-color:#fee2e2; color:#991b1b;' : 'background-color:#fef9c3; color:#854d0e;' }}">{{ $categories[$e['cat'] ?? 'other'][0] ?? 'Other' }}</span>
                        <span style="color:#64748b;">{{ $e['count'] ?? 1 }}&times;</span><br>
                        {{ \Illuminate\Support\Str::limit($e['msg'] ?? '', 240) }}
                    </td>
                </tr>
            @endforeach
            @if(count($p['events']) > 6)
                <tr><td style="padding:8px 14px; font-size:12px; color:#64748b;">+ {{ count($p['events']) - 6 }} more in the attached file</td></tr>
            @endif
        </table>
    @endforeach

    <p style="margin:18px 0 0 0; font-size:12px; line-height:18px; color:#94a3b8;">
        Sent automatically each night, only on days when something went wrong. Change the recipients with TRACKER_ERROR_REPORT_EMAILS in the backend .env file.
    </p>
@endsection
