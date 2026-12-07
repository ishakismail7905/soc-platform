{{-- $reports: plain arrays from ClientPortal::monthlyReports (id, client, month, generatedAt). --}}
@if ($reports === [])
    <p class="small">Monthly reports appear here once generated.</p>
@else
    <table aria-label="Monthly reports" class="table table-sm align-middle small">
        <caption class="visually-hidden">Monthly reports, newest first</caption>
        <tbody>
            @foreach ($reports as $report)
                <tr>
                    <th scope="row" class="fw-normal">
                        {{ $report['month'] }}@if (count(array_unique(array_column($reports, 'client'))) > 1) · {{ $report['client'] }}@endif
                        <div class="text-body-secondary">Generated {{ $report['generatedAt']->format('d M Y H:i') }} MYT</div>
                    </th>
                    <td class="text-end"><a href="{{ route('portal.reports.download', $report['id']) }}">Download PDF<span class="visually-hidden"> for {{ $report['month'] }}</span></a></td>
                </tr>
            @endforeach
        </tbody>
    </table>
@endif
