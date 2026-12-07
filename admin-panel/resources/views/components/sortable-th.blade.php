@props([
    'column',
    'label',
    'sort',
    'dir',
    'route',
    'routeParams' => [],
])

@php
    $isActive = $sort === $column;
    $isExplicitSort = request()->filled('sort');
    $nextDir = $isActive && $dir === 'desc' ? 'asc' : 'desc';
    $queryBase = array_merge(request()->except(['page', 'sort', 'dir']), $routeParams);
    $href = route($route, array_merge($queryBase, [
        'sort' => $column,
        'dir' => $nextDir,
    ]));
    $clearHref = route($route, $queryBase);
@endphp

<th {{ $attributes->merge(['class' => 'text-nowrap']) }}>
    <span class="d-inline-flex align-items-center gap-1">
        <a href="{{ $href }}"
            class="text-body text-decoration-none d-inline-flex align-items-center gap-1">
            <span>{{ $label }}</span>
            @if ($isActive && $isExplicitSort)
                <i class="fas {{ $dir === 'asc' ? 'fa-arrow-up' : 'fa-arrow-down' }} text-primary fa-xs"></i>
            @else
                <i class="fas fa-sort text-muted fa-xs"></i>
            @endif
        </a>
        @if ($isActive && $isExplicitSort)
            <a href="{{ $clearHref }}"
                class="d-inline-flex align-items-center justify-content-center rounded-circle text-white text-decoration-none"
                style="width: 1rem; height: 1rem; min-width: 1rem; background: #696cff;"
                title="لغو سورت"
                aria-label="لغو سورت">
                <i class="fas fa-times" style="font-size: .5rem; line-height: 1;"></i>
            </a>
        @endif
    </span>
</th>
