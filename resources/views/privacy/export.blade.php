{{-- Readable part of a personal data export (App\Actions\Privacy\ExportCustomerData): one self-contained page, no assets. --}}
<!DOCTYPE html>
<html lang="it">
<head>
<meta charset="utf-8">
<meta name="robots" content="noindex">
<title>{{ __('admin.privacy.export.title', ['site' => config('brand.name')]) }}</title>
<style>
body { font: 15px/1.5 system-ui, sans-serif; max-width: 60rem; margin: 2rem auto; padding: 0 1rem; }
h1 { font-size: 1.5rem; } h2 { font-size: 1.2rem; margin-top: 2rem; border-bottom: 1px solid; } h3 { font-size: 1rem; margin: 1rem 0 .25rem; }
table { border-collapse: collapse; width: 100%; margin-bottom: 1rem; } th, td { text-align: left; vertical-align: top; padding: .25rem .5rem; border-bottom: 1px solid #ddd; overflow-wrap: anywhere; } th { width: 14rem; font-weight: 600; }
.nested { margin-left: 1rem; }
</style>
</head>
<body>
<h1>{{ __('admin.privacy.export.title', ['site' => config('brand.name')]) }}</h1>
<p>{{ __('admin.privacy.export.intro', ['date' => $date->format('d/m/Y H:i')]) }}</p>
@foreach($data as $section => $rows)
<h2>{{ __('admin.privacy.sections.'.$section) }}</h2>
@forelse($rows as $row)
@include('privacy.export-row', ['row' => $row])
@empty
<p>{{ __('admin.privacy.export.none') }}</p>
@endforelse
@endforeach
<p>{{ __('admin.privacy.export.outside') }}</p>
</body>
</html>
