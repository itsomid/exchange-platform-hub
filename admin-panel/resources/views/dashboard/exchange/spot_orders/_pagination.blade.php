@php
    $pagination = $pagination ?? [];
    $currentPage = max(1, (int) ($currentPage ?? 1));
    $perPage = max(1, (int) ($limit ?? 50));
    $pageParam = $pageParam ?? null;
    $tab = $tab ?? 'pending';
    $compact = (bool) ($compact ?? false);
    $shown = count($orders ?? []);
    $hasTotal = array_key_exists('total', $pagination) && $pagination['total'] !== null && $pagination['total'] !== '';
    $total = $hasTotal ? (int) $pagination['total'] : null;
    $hasNext = (bool) ($pagination['has_next'] ?? false);

    if ($total !== null) {
        $lastPage = max(1, (int) ceil($total / $perPage));
    } else {
        $lastPage = $hasNext ? $currentPage + 1 : $currentPage;
    }

    if ($hasNext && $currentPage >= $lastPage) {
        $lastPage = $currentPage + 1;
    }

    $from = $shown > 0 ? (($currentPage - 1) * $perPage) + 1 : 0;
    $to = $shown > 0 ? $from + $shown - 1 : 0;
    if ($total !== null && $to > $total) {
        $to = $total;
    }

    $showButtons = $pageParam && ($lastPage > 1 || $currentPage > 1);
    $showBar = $showButtons || (!$compact && $total !== null && $total > 0);

    $pagerUrl = function (int $page) use ($pageParam, $tab): string {
        $query = request()->query();
        $query[$pageParam] = $page;
        $query['tab'] = $tab;

        return route('admin.ref-exchange.spot-orders.index', $query);
    };

    $window = [];
    if ($showButtons && $total !== null) {
        if ($lastPage <= 7) {
            $window = range(1, $lastPage);
        } else {
            $window[] = 1;
            $start = max(2, $currentPage - 1);
            $end = min($lastPage - 1, $currentPage + 1);
            if ($start > 2) {
                $window[] = '…';
            }
            for ($i = $start; $i <= $end; $i++) {
                $window[] = $i;
            }
            if ($end < $lastPage - 1) {
                $window[] = '…';
            }
            $window[] = $lastPage;
        }
    }
@endphp

@if ($showBar)
    <div class="spot-pager {{ $compact ? 'spot-pager-compact' : '' }}">
        @unless ($compact)
            <div class="small text-muted">
                @if ($shown > 0 && $total !== null)
                    نمایش {{ number_format($from) }} تا {{ number_format($to) }} از {{ number_format($total) }}
                @elseif ($shown > 0)
                    نمایش {{ number_format($shown) }} سفارش
                @else
                    صفحه {{ number_format($currentPage) }}
                @endif
            </div>
        @endunless

        @if ($showButtons)
            <nav aria-label="صفحه‌بندی">
                <ul class="pagination pagination-sm mb-0">
                    <li class="page-item {{ $currentPage <= 1 ? 'disabled' : '' }}">
                        @if ($currentPage <= 1)
                            <span class="page-link" aria-label="صفحه قبل"><i class="fa-light fa-chevron-right"></i></span>
                        @else
                            <a class="page-link" href="{{ $pagerUrl($currentPage - 1) }}" aria-label="صفحه قبل"><i class="fa-light fa-chevron-right"></i></a>
                        @endif
                    </li>

                    @if ($total === null)
                        <li class="page-item active" aria-current="page">
                            <span class="page-link">{{ $currentPage }}</span>
                        </li>
                        @if ($hasNext)
                            <li class="page-item">
                                <a class="page-link" href="{{ $pagerUrl($currentPage + 1) }}">{{ $currentPage + 1 }}</a>
                            </li>
                        @endif
                    @else
                        @foreach ($window as $item)
                            @if ($item === '…')
                                <li class="page-item disabled"><span class="page-link">…</span></li>
                            @elseif ((int) $item === $currentPage)
                                <li class="page-item active" aria-current="page"><span class="page-link">{{ $item }}</span></li>
                            @else
                                <li class="page-item">
                                    <a class="page-link" href="{{ $pagerUrl((int) $item) }}">{{ $item }}</a>
                                </li>
                            @endif
                        @endforeach
                    @endif

                    <li class="page-item {{ $currentPage >= $lastPage && ! $hasNext ? 'disabled' : '' }}">
                        @if ($currentPage >= $lastPage && ! $hasNext)
                            <span class="page-link" aria-label="صفحه بعد"><i class="fa-light fa-chevron-left"></i></span>
                        @else
                            <a class="page-link" href="{{ $pagerUrl($currentPage + 1) }}" aria-label="صفحه بعد"><i class="fa-light fa-chevron-left"></i></a>
                        @endif
                    </li>
                </ul>
            </nav>
        @endif
    </div>
@endif
