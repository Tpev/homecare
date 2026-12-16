LoLo Care
Home care assessment

{!! $report['headline'] !!}

{!! $report['summary'] !!}
@if ($report['safety'])

{!! $report['safety'] !!}
@endif

LoLo support score   {!! $report['score']['display'] !!}{{ $report['score']['known'] ? '/'.$report['score']['max'] : '' }}
{!! $report['score']['explanation'] !!}

Extra help per week   {!! $report['hours']['display'] !!}
{!! $report['hours']['basis'] !!} {!! $report['hours']['note'] !!}

{!! $report['steps'][0]['title'] !!}
{!! $report['steps'][0]['description'] !!}

Your full report is attached as a PDF. It includes your weekly plan, suggestions for each activity and how LoLo calculated the estimates. Keep it somewhere private.

This report provides general guidance for planning care at home. It does not replace medical advice.

This one-time email was requested through LoLo Care’s home care assessment. If you didn’t request it, please delete it.
