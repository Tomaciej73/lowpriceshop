@props(['url'])
<tr>
<td class="header">
<a href="{{ $url }}" style="display: inline-block; color:#fafafa; font-size:24px; font-weight:bold; text-decoration:none">
<img src="{{ rtrim(config('app.url'), '/') }}/images/icon.png" width="34" height="34" alt="" style="display:inline-block;vertical-align:middle;border:0;margin-right:8px;border-radius:9px">
{{ config('app.name') }}
</a>
</td>
</tr>
