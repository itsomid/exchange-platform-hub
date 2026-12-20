@extends('dashboard.layout.master')

@section('title', 'منوی آموزش')

@section('vendor-style')
    <style>
        .edu-builder-grid {
            display: grid;
            grid-template-columns: minmax(0, 1.15fr) minmax(280px, 0.85fr);
            gap: 1.25rem;
        }

        @media (max-width: 1199px) {
            .edu-builder-grid {
                grid-template-columns: 1fr;
            }
        }

        .edu-item {
            display: grid;
            grid-template-columns: 36px 44px minmax(0, 1fr) auto;
            gap: 12px;
            align-items: center;
            padding: 12px 14px;
            border: 1px solid rgba(67, 89, 113, 0.12);
            border-radius: 14px;
            background: #fff;
            transition: box-shadow 0.18s ease, border-color 0.18s ease, transform 0.18s ease;
        }

        .edu-item + .edu-item {
            margin-top: 10px;
        }

        .edu-item.is-inactive {
            opacity: 0.62;
        }

        .edu-item .drag-handle {
            cursor: grab;
            color: #a1acb8;
            text-align: center;
        }

        .edu-item-icon,
        .edu-icon-option,
        .edu-preview-icon {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 40px;
            height: 40px;
            border-radius: 12px;
            background: rgba(105, 108, 255, 0.08);
            color: #696cff;
        }

        .edu-item-icon svg,
        .edu-icon-option svg,
        .edu-preview-icon svg {
            width: 22px;
            height: 22px;
        }

        body.edu-dragging,
        body.edu-dragging * {
            cursor: grabbing !important;
        }

        .edu-item.edu-chosen {
            border-color: rgba(105, 108, 255, 0.35);
            box-shadow: 0 10px 24px rgba(67, 89, 113, 0.12);
        }

        .edu-item.edu-dragging-row {
            background: #fff;
            box-shadow: 0 16px 32px rgba(47, 43, 61, 0.16);
        }

        .edu-preview {
            background: #1b1630;
            color: #f4f5fb;
            border-radius: 16px;
            padding: 12px;
            min-height: 280px;
        }

        .edu-preview-title {
            color: rgba(255, 255, 255, 0.72);
            font-size: 12px;
            margin-bottom: 10px;
        }

        .edu-preview-grid {
            display: grid;
            grid-auto-flow: column;
            gap: 6px 10px;
        }

        .edu-preview-item {
            display: flex;
            align-items: center;
            gap: 10px;
            min-height: 64px;
            padding: 8px;
            border-radius: 12px;
            color: inherit;
            text-decoration: none;
        }

        .edu-preview-item:hover {
            background: rgba(255, 255, 255, 0.06);
        }

        .edu-preview-copy {
            min-width: 0;
        }

        .edu-preview-copy strong {
            display: block;
            font-size: 13px;
            font-weight: 600;
        }

        .edu-preview-copy span {
            display: block;
            color: rgba(255, 255, 255, 0.58);
            font-size: 12px;
        }

        .edu-icon-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(92px, 1fr));
            gap: 10px;
        }

        .edu-icon-option {
            width: 100%;
            height: auto;
            min-height: 84px;
            flex-direction: column;
            gap: 8px;
            padding: 10px 8px;
            border: 1px solid rgba(67, 89, 113, 0.14);
            background: #fff;
            color: #566a7f;
            cursor: pointer;
        }

        .edu-icon-option.is-selected {
            border-color: #696cff;
            background: rgba(105, 108, 255, 0.08);
            color: #696cff;
        }

        .edu-icon-option small {
            font-size: 11px;
            line-height: 1.3;
            text-align: center;
        }

        .edu-icon-group + .edu-icon-group {
            margin-top: 16px;
        }
    </style>
@endsection

@section('content')
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
        <div>
            <h4 class="mb-1">سازنده منوی آموزش</h4>
            <p class="text-muted mb-0">عنوان منو، آیتم‌ها، آیکون‌ها و ترتیب نمایش در سایت را از همین صفحه مدیریت کنید.</p>
        </div>
        <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#eduItemModal" id="eduAddBtn">
            <i class="fas fa-plus me-1"></i> افزودن آیتم
        </button>
    </div>

    @if (session('success'))
        <div class="alert alert-success">{{ session('success') }}</div>
    @endif

    @if ($errors->any())
        <div class="alert alert-danger">
            <ul class="mb-0">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="card mb-4">
        <div class="card-body">
            <form method="POST" action="{{ route('admin.site-menu.education.update') }}" class="row g-3 align-items-end">
                @csrf
                @method('PATCH')
                <div class="col-md-6">
                    <label class="form-label" for="eduMenuTitle">عنوان منو در سایت</label>
                    <input id="eduMenuTitle" type="text" name="title" class="form-control" maxlength="80"
                        value="{{ old('title', $menu->title) }}" required>
                </div>
                <div class="col-md-3">
                    <div class="form-check form-switch mb-2">
                        <input type="hidden" name="is_active" value="0">
                        <input class="form-check-input" type="checkbox" role="switch" id="eduMenuActive" name="is_active"
                            value="1" @checked(old('is_active', $menu->is_active))>
                        <label class="form-check-label" for="eduMenuActive">نمایش منو در سایت</label>
                    </div>
                </div>
                <div class="col-md-3 text-md-end">
                    <button type="submit" class="btn btn-primary">ذخیره عنوان منو</button>
                </div>
            </form>
        </div>
    </div>

    <div class="edu-builder-grid">
        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h5 class="mb-0">آیتم‌های منو</h5>
                <span class="text-muted small">برای تغییر ترتیب، ردیف را بکشید</span>
            </div>
            <div class="card-body">
                <div id="eduItems">
                    @forelse ($items as $item)
                        <div class="edu-item {{ $item->is_active ? '' : 'is-inactive' }}" data-id="{{ $item->id }}"
                            data-title="{{ $item->title }}" data-description="{{ $item->description }}"
                            data-url="{{ $item->url }}" data-icon="{{ $item->icon }}"
                            data-active="{{ $item->is_active ? '1' : '0' }}"
                            data-new-tab="{{ $item->open_in_new_tab ? '1' : '0' }}">
                            <div class="drag-handle" title="جابجایی"><i class="fas fa-grip-vertical"></i></div>
                            <div class="edu-item-icon">{!! \App\Data\EducationMenuIcons::svg($item->icon) !!}</div>
                            <div class="min-w-0">
                                <div class="fw-semibold text-truncate">{{ $item->title }}</div>
                                <div class="text-muted small text-truncate">{{ $item->description ?: 'بدون توضیح' }}</div>
                                <div class="text-muted small text-truncate" dir="ltr">{{ $item->url }}</div>
                            </div>
                            <div class="d-flex gap-1">
                                <button type="button" class="btn btn-sm btn-outline-primary edu-edit-btn">ویرایش</button>
                                <form method="POST" action="{{ route('admin.site-menu.education.items.destroy', $item) }}"
                                    onsubmit="return confirm('این آیتم از منو حذف شود؟')">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="btn btn-sm btn-outline-danger">حذف</button>
                                </form>
                            </div>
                        </div>
                    @empty
                        <div class="text-center text-muted py-5">هنوز آیتمی برای این منو ساخته نشده است.</div>
                    @endforelse
                </div>
            </div>
        </div>

        <div class="card">
            <div class="card-header">
                <h5 class="mb-0">پیش‌نمایش منو</h5>
            </div>
            <div class="card-body">
                <div class="edu-preview" dir="rtl">
                    <div class="edu-preview-title" id="eduPreviewTitle">{{ $menu->title }}</div>
                    <div class="edu-preview-grid" id="eduPreviewGrid">
                        @foreach ($items->where('is_active', true) as $item)
                            <div class="edu-preview-item" data-preview-id="{{ $item->id }}">
                                <span class="edu-preview-icon">{!! \App\Data\EducationMenuIcons::svg($item->icon) !!}</span>
                                <span class="edu-preview-copy">
                                    <strong>{{ $item->title }}</strong>
                                    <span>{{ $item->description }}</span>
                                </span>
                            </div>
                        @endforeach
                    </div>
                    @if ($items->where('is_active', true)->isEmpty())
                        <div class="text-white-50 small" id="eduPreviewEmpty">آیتم فعالی برای نمایش وجود ندارد.</div>
                    @endif
                </div>
            </div>
        </div>
    </div>

    <div class="modal fade" id="eduItemModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-scrollable">
            <form class="modal-content" id="eduItemForm" method="POST"
                action="{{ route('admin.site-menu.education.items.store') }}">
                @csrf
                <input type="hidden" name="_method" id="eduItemMethod" value="POST">
                <div class="modal-header">
                    <h5 class="modal-title" id="eduItemModalTitle">افزودن آیتم</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="بستن"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label" for="eduItemTitle">عنوان</label>
                            <input id="eduItemTitle" name="title" class="form-control" maxlength="80" required
                                value="{{ old('title') }}">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="eduItemDescription">توضیح کوتاه</label>
                            <input id="eduItemDescription" name="description" class="form-control" maxlength="160"
                                value="{{ old('description') }}">
                        </div>
                        <div class="col-12">
                            <label class="form-label" for="eduItemUrl">لینک</label>
                            <input id="eduItemUrl" name="url" class="form-control" dir="ltr" maxlength="500" required
                                value="{{ old('url') }}" placeholder="https://bitexroom.com/...">
                        </div>
                        <div class="col-md-6">
                            <div class="form-check form-switch">
                                <input type="hidden" name="is_active" value="0">
                                <input class="form-check-input" type="checkbox" id="eduItemActive" name="is_active"
                                    value="1" @checked(old('is_active', true))>
                                <label class="form-check-label" for="eduItemActive">نمایش در سایت</label>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-check form-switch">
                                <input type="hidden" name="open_in_new_tab" value="0">
                                <input class="form-check-input" type="checkbox" id="eduItemNewTab" name="open_in_new_tab"
                                    value="1" @checked(old('open_in_new_tab', true))>
                                <label class="form-check-label" for="eduItemNewTab">باز شدن در زبانه جدید</label>
                            </div>
                        </div>
                        <div class="col-12">
                            <label class="form-label">آیکون</label>
                            <input type="hidden" name="icon" id="eduItemIcon" value="{{ old('icon', 'edu-book') }}">
                            @foreach (collect($icons)->groupBy('group') as $group => $groupIcons)
                                <div class="edu-icon-group">
                                    <div class="text-muted small mb-2">{{ \App\Data\EducationMenuIcons::groupLabel($group) }}</div>
                                    <div class="edu-icon-grid">
                                        @foreach ($groupIcons as $icon)
                                            <button type="button" class="edu-icon-option" data-icon="{{ $icon['key'] }}">
                                                {!! $icon['svg'] !!}
                                                <small>{{ $icon['label'] }}</small>
                                            </button>
                                        @endforeach
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">انصراف</button>
                    <button type="submit" class="btn btn-primary">ذخیره آیتم</button>
                </div>
            </form>
        </div>
    </div>
@endsection

@push('scripts')
    <script src="https://cdn.jsdelivr.net/npm/sortablejs@1.15.3/Sortable.min.js"></script>
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const list = document.getElementById('eduItems');
            const previewGrid = document.getElementById('eduPreviewGrid');
            const titleInput = document.getElementById('eduMenuTitle');
            const previewTitle = document.getElementById('eduPreviewTitle');
            const form = document.getElementById('eduItemForm');
            const methodInput = document.getElementById('eduItemMethod');
            const modalTitle = document.getElementById('eduItemModalTitle');
            const iconInput = document.getElementById('eduItemIcon');
            const storeUrl = @json(route('admin.site-menu.education.items.store'));
            const updateUrlTemplate = @json(route('admin.site-menu.education.items.update', ['item' => '__ID__']));
            const iconSvgs = @json(collect($icons)->mapWithKeys(fn ($icon) => [$icon['key'] => $icon['svg']]));

            function selectIcon(key) {
                iconInput.value = key;
                document.querySelectorAll('.edu-icon-option').forEach(function(button) {
                    button.classList.toggle('is-selected', button.dataset.icon === key);
                });
            }

            function openCreateModal() {
                form.action = storeUrl;
                methodInput.value = 'POST';
                modalTitle.textContent = 'افزودن آیتم';
                document.getElementById('eduItemTitle').value = '';
                document.getElementById('eduItemDescription').value = '';
                document.getElementById('eduItemUrl').value = '';
                document.getElementById('eduItemActive').checked = true;
                document.getElementById('eduItemNewTab').checked = true;
                selectIcon('edu-book');
            }

            function openEditModal(row) {
                form.action = updateUrlTemplate.replace('__ID__', row.dataset.id);
                methodInput.value = 'PATCH';
                modalTitle.textContent = 'ویرایش آیتم';
                document.getElementById('eduItemTitle').value = row.dataset.title || '';
                document.getElementById('eduItemDescription').value = row.dataset.description || '';
                document.getElementById('eduItemUrl').value = row.dataset.url || '';
                document.getElementById('eduItemActive').checked = row.dataset.active === '1';
                document.getElementById('eduItemNewTab').checked = row.dataset.newTab === '1';
                selectIcon(row.dataset.icon || 'edu-book');
            }

            function refreshPreview() {
                const rows = Array.from(list.querySelectorAll('.edu-item'));
                previewGrid.innerHTML = '';
                const activeRows = rows.filter(function(row) {
                    return row.dataset.active === '1';
                });
                const columns = Math.max(1, Math.ceil(activeRows.length / 4));
                const rowCount = Math.min(4, Math.max(1, activeRows.length));
                previewGrid.style.gridTemplateRows = 'repeat(' + rowCount + ', minmax(0, 1fr))';
                previewGrid.style.gridTemplateColumns = 'repeat(' + columns + ', minmax(220px, 1fr))';

                activeRows.forEach(function(row) {
                    const item = document.createElement('div');
                    item.className = 'edu-preview-item';
                    item.innerHTML = '<span class="edu-preview-icon">' + (iconSvgs[row.dataset.icon] || '') +
                        '</span><span class="edu-preview-copy"><strong></strong><span></span></span>';
                    item.querySelector('strong').textContent = row.dataset.title || '';
                    item.querySelector('.edu-preview-copy span').textContent = row.dataset.description || '';
                    previewGrid.appendChild(item);
                });
            }

            document.getElementById('eduAddBtn').addEventListener('click', openCreateModal);
            document.querySelectorAll('.edu-edit-btn').forEach(function(button) {
                button.addEventListener('click', function() {
                    openEditModal(button.closest('.edu-item'));
                    bootstrap.Modal.getOrCreateInstance(document.getElementById('eduItemModal')).show();
                });
            });
            document.querySelectorAll('.edu-icon-option').forEach(function(button) {
                button.addEventListener('click', function() {
                    selectIcon(button.dataset.icon);
                });
            });
            titleInput.addEventListener('input', function() {
                previewTitle.textContent = titleInput.value || 'آموزش';
            });
            selectIcon(iconInput.value || 'edu-book');
            refreshPreview();

            if (list.querySelector('.edu-item')) {
                Sortable.create(list, {
                    handle: '.drag-handle',
                    animation: 150,
                    chosenClass: 'edu-chosen',
                    dragClass: 'edu-dragging-row',
                    onStart: function() {
                        document.body.classList.add('edu-dragging');
                    },
                    onEnd: function() {
                        document.body.classList.remove('edu-dragging');
                        const order = Array.from(list.querySelectorAll('.edu-item')).map(function(row) {
                            return Number(row.dataset.id);
                        });
                        fetch(@json(route('admin.site-menu.education.items.reorder')), {
                                method: 'POST',
                                headers: {
                                    'Content-Type': 'application/json',
                                    'Accept': 'application/json',
                                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                                },
                                body: JSON.stringify({
                                    order: order
                                }),
                            })
                            .then(function(res) {
                                return res.json().then(function(data) {
                                    if (!res.ok || !data.success) throw new Error();
                                    refreshPreview();
                                    Toastify({
                                        text: 'ترتیب آیتم‌ها ذخیره شد.',
                                        duration: 3000,
                                        gravity: 'top',
                                        position: 'right',
                                        style: {
                                            background: '#28C76F'
                                        },
                                    }).showToast();
                                });
                            })
                            .catch(function() {
                                Toastify({
                                    text: 'ذخیره ترتیب انجام نشد. صفحه را دوباره بارگذاری کنید.',
                                    duration: 5000,
                                    gravity: 'top',
                                    position: 'right',
                                    style: {
                                        background: '#EA5455'
                                    },
                                }).showToast();
                            });
                    },
                });
            }

            @if ($errors->any())
                bootstrap.Modal.getOrCreateInstance(document.getElementById('eduItemModal')).show();
            @endif
        });
    </script>
@endpush
