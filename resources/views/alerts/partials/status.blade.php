@php($labels = ['new' => 'New', 'suppressed' => 'Suppressed', 'false_positive' => 'False Positive', 'linked' => 'Linked to Case'])
<span class="badge rounded-pill border text-body">{{ $labels[$status] ?? ucfirst(str_replace('_', ' ', $status)) }}</span>
