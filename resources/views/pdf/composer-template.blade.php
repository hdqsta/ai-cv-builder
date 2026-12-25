@php $header = $document->header ?? []; @endphp
<!DOCTYPE html>
<html lang="{{ $document->language }}">
<head>
<meta charset="utf-8">
<title>{{ $header['name'] ?? $document->name }}</title>
{{-- Mirrors the personal HTML template's CSS (flexbox -> tables, DomPDF has no flexbox). Font sizes and px spacing are the template's x0.84:
     Chrome printed the template at that effective size, so this keeps the same 2-page layout. --}}
<style>
  @page { size: A4; margin: 13mm 14mm 13mm 14mm; }
  body { font-family: "Helvetica", Arial, sans-serif; color: #111; font-size: 8.1pt; line-height: 1.38; margin: 0; }
  h1 { font-size: 17.6pt; margin: 0 0 1.7px; }
  .headline { font-size: 8.8pt; color: #333; margin-bottom: 5px; }
  .contact { font-size: 7.6pt; color: #222; }
  .contact span { margin-right: 9px; white-space: nowrap; }
  .photo { position: absolute; top: 0; right: 0; max-width: 22mm; max-height: 29mm; }
  .has-photo { margin-right: 26mm; min-height: 28mm; }
  .has-photo .contact { word-wrap: break-word; }
  .has-photo .contact span { white-space: normal; }
  h2 { font-size: 8.2pt; letter-spacing: 1.2px; text-transform: uppercase; margin: 10.1px 0 5px; padding-bottom: 2.5px; border-bottom: 1.1px solid #111; }
  p { margin: 0; }
  .item { margin-bottom: 5.9px; page-break-inside: avoid; }
  table.row { width: 100%; border-collapse: collapse; }
  table.row td { padding: 0; vertical-align: baseline; }
  .title { font-weight: bold; font-size: 8.3pt; }
  .date { font-size: 7.6pt; white-space: nowrap; text-align: right; }
  .sub { font-style: italic; color: #333; font-size: 7.6pt; }
  .stack { color: #444; font-size: 7.2pt; margin: 0.8px 0; }
  ul { margin: 1.7px 0 0 15.1px; padding: 0; }
  li { margin: 0 0 0.8px; }
  table.skills { border-collapse: collapse; width: 100%; font-size: 7.6pt; }
  table.skills td { padding: 1.3px 0; vertical-align: top; }
  table.skills td.k { font-weight: bold; width: 32mm; padding-right: 6.7px; }
</style>
</head>
<body>
  @if ($photoSrc)<img class="photo" src="{{ $photoSrc }}" alt="">@endif
  <div class="{{ $photoSrc ? 'has-photo' : '' }}">
    <h1>{{ $header['name'] ?? '' }}</h1>
    @if (! empty($header['headline']))<div class="headline">{{ $header['headline'] }}</div>@endif
    <div class="contact">@foreach ($header['contact'] ?? [] as $c)<span>{{ $c }}</span>@endforeach</div>
  </div>

  @foreach ($sections as $section)
    @continue($section->blocks->isEmpty())
    <h2>{{ $section->heading }}</h2>

    @if ($section->type === 'skills')
      <table class="skills">
        @foreach ($section->blocks as $block)
          <tr><td class="k">{{ $block->title }}</td><td>{{ $block->body['paragraph'] ?? '' }}</td></tr>
        @endforeach
      </table>
    @else
      @if ($section->type === 'certification' && $section->blocks->every(fn ($b) => ! $b->title))
        <ul>@foreach ($section->blocks as $block)<li>{{ $block->body['paragraph'] ?? '' }}</li>@endforeach</ul>
      @else
        @foreach ($section->blocks as $block)
          <div class="item">
            @if ($block->title || $block->date)
              <table class="row"><tr>
                <td class="title">{{ $block->title }}</td>
                @if ($block->date)<td class="date">{{ $block->date }}</td>@endif
              </tr></table>
            @endif
            @if ($block->subtitle)<div class="sub">{{ $block->subtitle }}</div>@endif
            @if ($block->stack)<div class="stack">{{ $block->stack }}</div>@endif
            @if (isset($block->body['paragraph']))<p>{{ $block->body['paragraph'] }}</p>@endif
            @if (! empty($block->body['bullets']))
              <ul>@foreach ($block->body['bullets'] as $bullet)<li>{{ $bullet }}</li>@endforeach</ul>
            @endif
          </div>
        @endforeach
      @endif
    @endif
  @endforeach
</body>
</html>
