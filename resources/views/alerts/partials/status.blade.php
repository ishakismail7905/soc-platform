@php($labels = ['new' => 'New', 'suppressed' => 'Suppressed', 'false_positive' => 'False Positive', 'linked' => 'Linked to Case'])
<span class="status">{{ $labels[$status] ?? ucfirst(str_replace('_', ' ', $status)) }}</span>
