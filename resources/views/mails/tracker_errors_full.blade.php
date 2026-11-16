<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Tracker problems report - {{ $range }}</title>
<style>
  body { font-family: Arial, Helvetica, sans-serif; color: #1e293b; margin: 0; background: #f4f5f7; }
  .wrap { max-width: 960px; margin: 0 auto; padding: 24px 16px 60px; }
  h1 { margin: 0 0 4px; font-size: 24px; }
  .muted { color: #64748b; font-size: 13px; }
  .card { background: #fff; border: 1px solid #e5e7eb; border-radius: 10px; margin: 18px 0; overflow: hidden; }
  .head { padding: 12px 16px; background: #f8fafc; border-bottom: 1px solid #e5e7eb; }
  .ev { padding: 12px 16px; border-bottom: 1px solid #f1f5f9; font-size: 13px; line-height: 1.5; }
  .ev:last-child { border-bottom: 0; }
  .pill { display: inline-block; padding: 1px 8px; border-radius: 10px; font-size: 11px; font-weight: bold; margin-right: 6px; }
  .error { background: #fee2e2; color: #991b1b; } .warn { background: #fef9c3; color: #854d0e; }
  pre { background: #0f172a; color: #e2e8f0; padding: 10px 12px; border-radius: 6px; overflow-x: auto; font-size: 11px; white-space: pre-wrap; word-break: break-word; margin: 8px 0 0; }
  table.sum { border-collapse: collapse; width: 100%; background: #fff; border: 1px solid #e5e7eb; border-radius: 10px; }
  table.sum td { padding: 8px 14px; border-bottom: 1px solid #f1f5f9; font-size: 14px; }
</style>
</head>
<body>
<div class="wrap">
  <h1>Tracker problems report</h1>
  <div class="muted">{{ $range }} &middot; {{ $users }} {{ $users === 1 ? 'person' : 'people' }} &middot; {{ $problems }} different problems &middot; {{ $occurrences }} occurrences</div>

  <h3 style="margin-top:24px;">By kind</h3>
  <table class="sum">
    @foreach($byCat as $key => $n)
      <tr><td><strong>{{ $categories[$key][0] ?? $key }}</strong><br><span class="muted">{{ $categories[$key][1] ?? '' }}</span></td><td align="right"><strong>{{ $n }}&times;</strong></td></tr>
    @endforeach
  </table>

  @foreach($people as $p)
    <div class="card">
      <div class="head">
        <strong>{{ $p['name'] }}</strong> <span class="muted">&middot; user #{{ $p['user_id'] }} &middot; {{ $p['email'] }}</span><br>
        <span class="muted">{{ $p['date'] }} &middot; tracker v{{ $p['version'] ?: '?' }} &middot; {{ $p['os'] ?: 'unknown system' }} &middot; {{ $p['occurrences'] }} occurrences</span>
      </div>
      @foreach($p['events'] as $e)
        <div class="ev">
          <span class="pill {{ ($e['level'] ?? '') === 'error' ? 'error' : 'warn' }}">{{ ($e['level'] ?? '') === 'error' ? 'ERROR' : 'WARNING' }}</span>
          <span class="pill" style="background:#e0e7ff;color:#3730a3;">{{ $categories[$e['cat'] ?? 'other'][0] ?? 'Other' }}</span>
          <strong>{{ $e['count'] ?? 1 }}&times;</strong>
          <span class="muted">first {{ $e['first'] ?? '' }} &middot; last {{ $e['last'] ?? '' }} &middot; {{ $e['src'] ?? '' }}</span>
          <div style="margin-top:4px;">{{ $e['msg'] ?? '' }}</div>
          @if(!empty($e['ctx']))<div class="muted" style="margin-top:4px;">Context: {{ $e['ctx'] }}</div>@endif
          @if(!empty($e['stack']))<pre>{{ $e['stack'] }}</pre>@endif
        </div>
      @endforeach
    </div>
  @endforeach
</div>
</body>
</html>
