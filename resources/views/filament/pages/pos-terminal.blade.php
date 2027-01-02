@php
    $shortcuts = \App\Filament\Pages\PosTerminal::SHORTCUTS;
@endphp

<div class="pos-root">
    @vite('resources/css/pos.css')

    <div x-data="posSystem()" class="bg-gray-50 text-gray-800 h-screen w-screen overflow-hidden flex flex-col font-sans" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">

        <!-- Hidden Thermal Receipt Print Target Frame -->
        <iframe id="receiptPrintFrame" style="position: absolute; width: 0; height: 0; border: 0; visibility: hidden;"></iframe>

        <!-- ================= HEADER ================= -->
        <header  class="relative bg-white border-b border-gray-200 h-16 flex items-center justify-between px-4 shrink-0 shadow-[0_2px_10px_-3px_rgba(0,0,0,0.05)] z-40">
            <div class="flex items-center gap-3 shrink-0">
                <!-- Logo area -->
                <div class="bg-primary-600 text-white p-1.5 rounded-lg shadow-sm">
                    <i class="ph ph-storefront text-xl"></i>
                </div>

                <!-- Register & Shift Status -->
                <div class="flex items-center gap-2 me-2">
                    <span class="font-bold text-gray-800 text-sm">{{ __('pos.terminal') }}</span>

                    <template x-if="storeId && activeShift">
                        <button type="button"
                                @if ($this->canManageOwnShift)
                                    @click="openShiftDrawerModal('movements')"
                                @endif
                                class="flex items-center gap-1.5 border border-emerald-200 bg-emerald-50 hover:bg-emerald-100 rounded-full px-2.5 py-0.5 text-[11px] font-bold text-emerald-800 transition-colors {{ $this->canManageOwnShift ? 'cursor-pointer' : 'cursor-default' }}"
                                title="{{ __('cash_shift.shift_drawer') }}">
                            <span class="w-1.5 h-1.5 rounded-full bg-emerald-500 animate-pulse"></span>
                            <span>{{ __('cash_shift.shift_open') }}</span>
                            <span class="text-emerald-700 font-semibold" dir="ltr" x-show="activeShift.opened_at_time" x-text="'· ' + activeShift.opened_at_time"></span>
                        </button>
                    </template>

                    <template x-if="storeId && !activeShift">
                        <button type="button"
                                @if ($this->canManageOwnShift)
                                    @click="openOpenShiftModal()"
                                @endif
                                class="flex items-center gap-1.5 border border-amber-200 bg-amber-50 hover:bg-amber-100 rounded-full px-2.5 py-0.5 text-[11px] font-bold text-amber-800 transition-colors {{ $this->canManageOwnShift ? 'cursor-pointer' : 'cursor-default' }}"
                                title="{{ __('cash_shift.open_shift') }}">
                            <span class="w-1.5 h-1.5 rounded-full bg-amber-500"></span>
                            <span>{{ __('cash_shift.shift_closed') }}</span>
                        </button>
                    </template>

                    <template x-if="!storeId">
                        <div class="flex items-center gap-1.5 border border-gray-200 bg-gray-100 rounded-full px-2.5 py-0.5 text-[11px] font-bold text-gray-600">
                            <span class="w-1.5 h-1.5 rounded-full bg-gray-400"></span>
                            <span>{{ __('pos.select_store') }}</span>
                        </div>
                    </template>
                </div>

                <!-- Header Dropdowns -->
                <div class="relative" x-data="{ open: false }">
                    <button @click="canSwitchStore ? open = !open : null" @click.outside="open = false" class="flex items-center gap-2 bg-primary-50 border border-primary-200 rounded-xl px-4 py-1.5 text-sm font-bold hover:bg-primary-100 transition-colors text-primary-600" :class="canSwitchStore ? 'cursor-pointer' : 'cursor-default'">
                        <i class="ph ph-warehouse text-lg"></i>
                        <span x-text="$wire.storeName"></span>
                        <i class="ph ph-caret-down text-primary-600/70 ms-1" x-show="canSwitchStore"></i>
                    </button>
                    <div x-show="open" x-transition x-cloak class="absolute top-full mt-2 start-0 min-w-[200px] bg-white border border-gray-200 shadow-lg rounded-xl z-50 py-2 max-h-64 overflow-y-auto">
                        <template x-for="store in $wire.storeList" :key="store.id">
                            <button @click="if ($wire.storeId !== store.id) { $wire.changeStore(store.id); } open = false" class="w-full text-start px-4 py-2 hover:bg-gray-50 text-sm font-medium" :class="$wire.storeId === store.id ? 'text-primary-600 bg-primary-50' : 'text-gray-700'">
                                <span x-text="store.name"></span>
                            </button>
                        </template>
                    </div>
                </div>

                <div class="relative" x-data="{ open: false }">
                    <button @click="open = !open" @click.outside="open = false" class="flex items-center gap-2 bg-white border border-gray-200 rounded-xl px-4 py-1.5 text-sm font-medium hover:bg-gray-50 transition-colors text-gray-600">
                        <i class="ph ph-folder text-primary-600/60 text-lg"></i> <span x-text="selectedCategoryName"></span> <i class="ph ph-caret-down text-gray-400 ms-1"></i>
                    </button>
                    <div x-show="open" x-transition x-cloak class="absolute top-full mt-2 start-0 min-w-[200px] bg-white border border-gray-200 shadow-lg rounded-xl z-50 py-2 max-h-64 overflow-y-auto">
                        <button @click="selectCategory(null); open = false" class="w-full text-start px-4 py-2 hover:bg-gray-50 text-sm font-medium" :class="!selectedCategoryId ? 'text-primary-600 bg-primary-50' : 'text-gray-700'">
                            {{ __('pos.all_categories') }}
                        </button>
                        <template x-for="cat in $wire.categoryList" :key="cat.id">
                            <button @click="selectCategory(cat.id); open = false" class="w-full text-start px-4 py-2 hover:bg-gray-50 text-sm font-medium" :class="selectedCategoryId === cat.id ? 'text-primary-600 bg-primary-50' : 'text-gray-700'">
                                <span x-text="cat.name"></span>
                            </button>
                        </template>
                    </div>
                </div>
            </div>

            <div class="flex items-center gap-3 shrink-0">
                @if ($this->canCreateSaleReturn)
                    <button type="button"
                            @click.stop="openSaleReturnModal()"
                            :disabled="!storeId"
                            class="flex items-center gap-1.5 bg-rose-50 hover:bg-rose-100 border border-rose-200 rounded-xl px-3 py-1.5 text-xs font-extrabold text-rose-700 transition-colors shadow-sm disabled:opacity-50 disabled:cursor-not-allowed"
                            :title="!storeId ? @js(__('pos.select_store_first')) : @js(__('pos.sale_return_btn').' ('.$shortcuts['sale_return'].')')">
                        <i class="ph ph-arrow-u-up-left text-base font-bold"></i>
                        <span>{{ __('pos.sale_return_btn') }}</span>
                    </button>
                @endif

                <!-- Customer Selector -->
                <div class="relative" x-data="{ open: false, search: '' }">
                    <button @click="open = !open" class="flex items-center gap-3 bg-primary-50/40 border border-primary-100 rounded-full ps-1.5 pe-4 py-1 hover:bg-primary-50 transition-colors">
                        <div class="w-8 h-8 rounded-full bg-primary-400 text-white flex items-center justify-center text-sm font-bold shadow-sm" x-text="selectedCustomerInitials"></div>
                        <div class="flex flex-col items-start leading-none">
                            <span class="text-[10px] font-bold text-gray-500 uppercase mb-0.5">{{ __('pos.customer') }}</span>
                            <span class="text-sm font-bold text-primary-600" x-text="selectedCustomerName"></span>
                        </div>
                        <i class="ph ph-caret-down text-gray-400 ms-1"></i>
                    </button>
                    <div x-show="open" @click.outside="open = false" x-transition x-cloak class="absolute top-full mt-2 end-0 w-64 bg-white border border-gray-200 shadow-lg rounded-xl z-50 p-2">
                        <div class="flex justify-between items-center mb-1.5 pb-1 border-b border-gray-100">
                            <span class="text-[10px] font-bold text-gray-400 uppercase tracking-wider">{{ __('pos.customer') }}</span>
                            @if ($this->canCreateCustomer)
                                <button type="button" @click="openCustomerModal(); open = false" class="text-xs font-bold text-primary-600 hover:text-primary-700 flex items-center gap-1 transition-colors">
                                    <i class="ph ph-plus text-xs"></i>
                                    <span>{{ __('pos.new_customer') }}</span>
                                </button>
                            @endif
                        </div>
                        <input type="text" x-model="search" placeholder="{{ __('pos.search_customer') }}" class="w-full border border-gray-200 rounded-lg px-3 py-2 text-sm font-medium focus:outline-none focus:border-primary-500 mb-2">
                        <div class="max-h-48 overflow-y-auto">
                            <button @click="selectCustomer(null); open = false" class="w-full text-start px-3 py-2 hover:bg-gray-50 rounded-lg text-sm font-medium" :class="!selectedCustomerId ? 'text-primary-600 bg-primary-50' : 'text-gray-700'">
                                {{ __('pos.walk_in') }}
                            </button>
                            <template x-for="c in $wire.customerList.filter(c => c.name.toLowerCase().includes(search.toLowerCase()) || (c.phone && c.phone.includes(search)))" :key="c.id">
                                <button @click="selectCustomer(c); open = false" class="w-full text-start px-3 py-2 hover:bg-gray-50 rounded-lg text-sm font-medium flex justify-between items-center" :class="selectedCustomerId === c.id ? 'text-primary-600 bg-primary-50' : 'text-gray-700'">
                                    <span x-text="c.name"></span>
                                    <span class="text-xs text-gray-400" x-text="c.phone"></span>
                                </button>
                            </template>
                        </div>
                    </div>
                </div>

                <!-- Tool Icons -->
                <div class="flex items-center gap-1.5 border-x border-gray-200 px-3 mx-1">
                    @if ($this->canCreateCustomer)
                        <button @click="openCustomerModal()" class="w-9 h-9 flex items-center justify-center text-gray-400 hover:text-gray-700 hover:bg-gray-100 rounded-lg transition-colors" title="{{ __('pos.create_customer') }}"><i class="ph ph-user-plus text-xl"></i></button>
                    @endif
                    <button @click="toggleFullscreen()" class="w-9 h-9 flex items-center justify-center text-gray-400 hover:text-gray-700 hover:bg-gray-100 rounded-lg transition-colors"><i class="ph ph-corners-out text-xl"></i></button>
                    <button type="button"
                            @click="toggleSoundMute()"
                            :aria-pressed="isSoundMuted ? 'true' : 'false'"
                            :aria-label="isSoundMuted ? @js(__('pos.unmute_sound')) : @js(__('pos.mute_sound'))"
                            :title="isSoundMuted ? @js(__('pos.sound_off')) : @js(__('pos.sound_on'))"
                            :class="isSoundMuted ? 'text-amber-600 bg-amber-50 border border-amber-200 hover:bg-amber-100' : 'text-gray-400 hover:text-gray-700 hover:bg-gray-100'"
                            class="w-9 h-9 flex items-center justify-center rounded-lg transition-colors">
                        <i class="ph text-xl" :class="isSoundMuted ? 'ph-speaker-slash' : 'ph-speaker-high'"></i>
                    </button>
                    @if (is_bilingual_enabled())
                        @php
                            $isArabicLocale = app()->getLocale() === 'ar';
                            $nextLocale = $isArabicLocale ? 'en' : 'ar';
                            $nextLocaleLabel = $isArabicLocale ? 'EN' : 'ع';
                        @endphp
                        <button type="button"
                                @click="switchPosLanguage('{{ $nextLocale }}')"
                                :disabled="isProcessing"
                                class="h-9 px-2.5 flex items-center justify-center gap-1 text-gray-500 hover:text-primary-600 hover:bg-primary-50 rounded-lg border border-transparent hover:border-primary-100 transition-colors text-xs font-extrabold disabled:opacity-50"
                                title="{{ __('pos.switch_language') }}">
                            <i class="ph ph-globe text-base"></i>
                            <span>{{ $nextLocaleLabel }}</span>
                        </button>
                    @endif
                </div>

                <!-- Cashier Display -->
                <div class="flex items-center gap-2 px-3 py-1 bg-gray-50 rounded-xl border border-gray-200 text-xs text-gray-700">
                    <div class="w-7 h-7 rounded-full bg-primary-100 text-primary-600 flex items-center justify-center font-bold text-xs">
                        <i class="ph ph-user"></i>
                    </div>
                    <div class="flex flex-col text-start leading-tight">
                        <span class="text-[9px] font-bold text-gray-400 uppercase tracking-wider">{{ __('pos.cashier') }}</span>
                        <span class="font-bold text-gray-800 text-xs truncate max-w-[120px]">{{ auth()->user()->name }}</span>
                    </div>
                </div>

                <!-- User Profile / Close -->
                <a href="{{ url('/') }}" class="w-9 h-9 rounded-full bg-danger-50 flex items-center justify-center text-danger-600 hover:bg-danger-100 transition-colors cursor-pointer" title="{{ __('pos.exit_pos') }}">
                    <i class="ph ph-power text-base font-bold"></i>
                </a>
            </div>
        </header>

        <main class="flex-1 flex overflow-hidden">

            <!-- ================= LEFT PANEL (Cart - 40%) ================= -->
            <section class="w-2/5 flex flex-col bg-white border-e border-gray-200 shadow-[4px_0_15px_-3px_rgba(0,0,0,0.03)] z-20">

                <!-- Cart Header -->
                <div class="p-5 flex items-center justify-between border-b border-gray-200 bg-white shrink-0 shadow-sm relative z-20">
                    <div class="flex items-center gap-3">
                        <div class="w-10 h-10 bg-primary-100 text-primary-600 rounded-xl flex items-center justify-center shadow-inner">
                            <i class="ph ph-shopping-bag text-xl font-bold"></i>
                        </div>
                        <div>
                            <h2 class="text-lg font-extrabold text-gray-800 leading-tight">{{ __('pos.current_cart') }}</h2>
                            <p class="text-xs font-bold text-gray-400"><span x-text="cartItemCount"></span> {{ __('pos.items') }}</p>
                        </div>
                    </div>
                    <div class="flex items-center gap-2">
                        <button type="button"
                                @click="openHeldInvoicesModal()"
                                class="w-9 h-9 flex items-center justify-center bg-gray-50 rounded-xl border border-gray-200 hover:text-amber-600 hover:bg-amber-50 hover:border-amber-200 text-gray-500 transition-all shadow-sm group relative"
                                title="{{ __('pos.held_carts') }} ({{ $shortcuts['held_carts'] }} / {{ $shortcuts['held_carts_alt'] }})">
                            <i class="ph ph-receipt font-bold text-lg group-hover:scale-110 transition-transform"></i>
                            <span x-show="heldCartsCount > 0" x-text="heldCartsCount" class="absolute -top-1 -right-1 flex h-4 min-w-4 px-1 items-center justify-center rounded-full bg-amber-500 text-[10px] font-bold text-white ring-2 ring-white"></span>
                        </button>
                        <button @click="openExtraItemsModal()" class="w-9 h-9 flex items-center justify-center text-primary-600 bg-primary-50 rounded-xl border border-primary-100 hover:bg-primary-100 hover:border-primary-200 transition-all shadow-sm group relative" title="{{ __('pos.extra_items_tooltip') }}">
                            <i class="ph ph-plus-minus font-bold text-lg group-hover:scale-110 transition-transform"></i>
                            <span x-show="extraItems.length > 0" class="absolute -top-1 -right-1 flex h-3 w-3 items-center justify-center rounded-full bg-danger-500 text-[9px] font-bold text-white ring-2 ring-white"></span>
                        </button>
                        @if ($this->canHoldCart)
                            <button type="button"
                                    @click="openHoldModal()"
                                    :disabled="cart.length === 0 || isProcessing || hasInvalidCartItems"
                                    :class="(cart.length === 0 || isProcessing || hasInvalidCartItems) ? 'opacity-40 cursor-not-allowed' : 'hover:text-amber-600 hover:bg-amber-50 hover:border-amber-200 text-gray-500'"
                                    class="w-9 h-9 flex items-center justify-center bg-gray-50 rounded-xl border border-gray-200 transition-all shadow-sm group"
                                    :title="hasInvalidCartItems ? '{{ __('pos.resolve_cart_issues') }}' : '{{ __('pos.hold_cart_tooltip', ['key' => $shortcuts['hold_cart']]) }}'">
                                <i class="ph ph-pause font-bold text-lg group-hover:scale-110 transition-transform" x-show="!isProcessing"></i>
                                <i class="ph ph-spinner animate-spin text-sm" x-show="isProcessing" x-cloak></i>
                            </button>
                        @endif
                        <button @click="confirmClearCart()"
                                :disabled="cart.length === 0"
                                :class="cart.length === 0 ? 'opacity-40 cursor-not-allowed' : 'hover:text-danger-600 hover:bg-danger-50 hover:border-danger-200'"
                                class="w-9 h-9 flex items-center justify-center text-gray-500 bg-gray-50 rounded-xl border border-gray-200 transition-all shadow-sm group"
                                title="{{ __('pos.clear') }} ({{ $shortcuts['clear_cart'] }})">
                            <i class="ph ph-trash font-bold text-lg group-hover:scale-110 transition-transform"></i>
                        </button>
                    </div>
                </div>

                <!-- Cart Items Container -->
                <div class="flex-1 overflow-y-auto p-3 bg-gray-50/30">
                    <!-- Resumed Draft Banner -->
                    <div x-show="resumedInvoiceId" x-cloak class="mb-3 p-3 bg-amber-50 border border-amber-200 rounded-xl flex items-center justify-between text-xs text-amber-900 shadow-sm">
                        <div class="flex items-center gap-2 overflow-hidden">
                            <i class="ph ph-note-pencil text-amber-600 text-base shrink-0"></i>
                            <div class="truncate">
                                <span class="font-bold">{{ __('pos.editing_held_cart') }}:</span>
                                <span class="font-mono font-extrabold text-amber-800" x-text="resumedInvoiceNumber"></span>
                                <template x-if="resumedHoldReference">
                                    <span class="ms-1.5 px-2 py-0.5 rounded-md bg-amber-200 text-amber-900 font-extrabold" x-text="resumedHoldReference"></span>
                                </template>
                            </div>
                        </div>
                        <div class="flex items-center gap-1.5 shrink-0 ms-2">
                            @if ($this->canPrintReceipt)
                                <button type="button" @click="printDraftSlip(resumedInvoiceId)" class="p-1.5 text-amber-700 hover:text-amber-950 hover:bg-amber-100 rounded-lg transition-colors flex items-center gap-1 text-[11px] font-bold" title="{{ __('pos.print_slip') }}">
                                    <i class="ph ph-printer text-sm"></i>
                                    <span class="hidden sm:inline">{{ __('pos.print_slip') }}</span>
                                </button>
                            @endif
                            <button type="button" @click="unlinkResumedCart()" class="text-[11px] font-bold text-amber-700 hover:text-amber-950 underline px-1 py-0.5 transition-colors" title="{{ __('pos.unlink_draft') }}">
                                {{ __('pos.unlink_draft') }}
                            </button>
                        </div>
                    </div>
                    <template x-for="(item, index) in cart" :key="item.variant_id">
                        <div :id="'cart-item-' + item.variant_id"
                             class="flex flex-col p-3 mb-2 rounded-xl border shadow-sm relative group transition-all duration-300"
                             :class="lastScannedVariantId === item.variant_id ? 'border-emerald-400 ring-2 ring-emerald-200 bg-emerald-50/40' : 'border-gray-200 bg-white hover:border-primary-200'">
                            <div class="flex justify-between items-start mb-3">
                                <div class="pe-4">
                                    <h4 class="font-bold text-sm text-gray-800 leading-tight mb-1" x-text="item.name"></h4>

                                    <!-- Price Type Toggle / Indicator -->
                                    <template x-if="item.wholesale_enabled">
                                        <div class="flex items-center mt-2 bg-gray-100 rounded-lg p-0.5 w-fit">
                                            <button @click="togglePriceType(index, 'retail')" class="px-2 py-1 text-[10px] font-bold uppercase tracking-wide rounded-md transition-all" :class="item.priceType === 'retail' ? 'bg-white text-primary-600 shadow-sm' : 'text-gray-500 hover:text-gray-700'" title="{{ __('pos.retail_tooltip') }}">{{ __('pos.retail') }}</button>
                                            <button @click="togglePriceType(index, 'wholesale')" class="px-2 py-1 text-[10px] font-bold uppercase tracking-wide rounded-md transition-all" :class="item.priceType === 'wholesale' ? 'bg-white text-primary-600 shadow-sm' : 'text-gray-500 hover:text-gray-700'" title="{{ __('pos.wholesale_tooltip') }}">{{ __('pos.wholesale') }}</button>
                                        </div>
                                    </template>
                                    <template x-if="!item.wholesale_enabled">
                                        <div class="flex items-center mt-2 bg-gray-100 rounded-lg p-0.5 w-fit">
                                            <span class="px-2 py-1 text-[10px] font-bold uppercase tracking-wide rounded-md bg-white text-gray-600 shadow-sm border border-gray-100/50" title="{{ __('pos.retail_tooltip') }}">
                                                {{ __('pos.retail') }}
                                            </span>
                                        </div>
                                    </template>

                                    <!-- Wholesale Info & Minimum Qty Warning -->
                                    <template x-if="item.priceType === 'wholesale' && item.wholesale_qty_threshold > 0">
                                        <div class="mt-1 flex flex-col gap-0.5">
                                            <span class="text-[10px] font-bold text-primary-700 bg-primary-50 border border-primary-200 px-1.5 py-0.5 rounded w-fit"
                                                  x-text="'{{ __('pos.wholesale_min_qty_warning', ['qty' => '']) }}' + item.wholesale_qty_threshold + ' ' + (item.uom_name || '')">
                                            </span>
                                            <span x-show="item.qty < item.wholesale_qty_threshold"
                                                  class="text-[10px] font-bold text-danger-600 bg-danger-50 border border-danger-200 px-1.5 py-0.5 rounded flex items-center gap-1 w-fit animate-pulse">
                                                <i class="ph ph-warning-circle text-xs"></i>
                                                <span>{{ __('pos.wholesale_min_qty_error') }} (<span x-text="item.wholesale_qty_threshold"></span>)</span>
                                            </span>
                                        </div>
                                    </template>

                                    <!-- Inactive Item Warning -->
                                    <div x-show="item.is_active === false" class="mt-1 text-[10px] font-bold text-danger-600 bg-danger-50 border border-danger-200 px-1.5 py-0.5 rounded flex items-center gap-1 w-fit">
                                        <i class="ph ph-prohibit text-xs"></i>
                                        <span>{{ __('pos.inactive') }}</span>
                                    </div>

                                    <!-- Stock Insufficient Warning -->
                                    <div x-show="item.stock !== undefined && item.qty > item.stock" class="mt-1 text-[10px] font-bold text-danger-600 bg-danger-50 border border-danger-200 px-1.5 py-0.5 rounded flex items-center gap-1 w-fit">
                                        <i class="ph ph-warning text-xs"></i>
                                        <span>{{ __('pos.insufficient_stock') }} ({{ __('pos.stock') }}: <span x-text="item.stock"></span>)</span>
                                    </div>
                                </div>
                                <div class="text-end">
                                    <!-- Line Subtotal Before Discount (Strikethrough if discounted) -->
                                    <span x-show="item.discountAmount > 0"
                                          class="line-through text-xs text-gray-400 font-semibold block"
                                          x-text="currencySymbol + ' ' + ((item.priceType === 'wholesale' ? item.wholesale_price : item.retail_price) * item.qty).toFixed(2)">
                                    </span>
                                    <!-- Net Line Total -->
                                    <span class="font-extrabold text-primary-600 text-sm block"
                                          x-text="currencySymbol + ' ' + ((item.priceType === 'wholesale' ? item.wholesale_price : item.retail_price) * item.qty - (item.discountType === 'percentage' ? ((item.priceType === 'wholesale' ? item.wholesale_price : item.retail_price) * (item.discountAmount/100) * item.qty) : (item.discountAmount * item.qty))).toFixed(2)">
                                    </span>
                                    <!-- Unit Price (Strikethrough original if discounted) -->
                                    <div class="text-[10px] text-gray-400 font-bold flex items-center justify-end gap-1">
                                        <template x-if="item.discountAmount > 0">
                                            <span class="line-through text-gray-400" x-text="currencySymbol + ' ' + (item.priceType === 'wholesale' ? item.wholesale_price : item.retail_price).toFixed(2)"></span>
                                        </template>
                                        <span x-text="currencySymbol + ' ' + ((item.priceType === 'wholesale' ? item.wholesale_price : item.retail_price) - (item.discountType === 'percentage' ? ((item.priceType === 'wholesale' ? item.wholesale_price : item.retail_price) * (item.discountAmount/100)) : item.discountAmount)).toFixed(2) + ' / ' + (item.uom_name || '{{ __('pos.each') }}')"></span>
                                    </div>
                                </div>
                            </div>

                            <div class="flex items-center justify-between mt-auto">
                                <div class="flex items-center bg-gray-50 border border-gray-200 rounded-lg p-0.5">
                                    <button @click="updateQty(index, -1)" class="w-7 h-7 flex items-center justify-center text-gray-500 hover:text-danger-600 hover:bg-danger-50 rounded-md transition-colors" title="{{ __('pos.decrease_qty') }}"><i class="ph ph-minus font-bold text-xs"></i></button>
                                    <div class="flex items-center gap-1 px-1">
                                        <input type="number"
                                               :value="item.qty"
                                               :step="item.allow_decimals ? (1 / Math.pow(10, item.allowed_decimals || 1)) : 1"
                                               :min="item.allow_decimals ? (1 / Math.pow(10, item.allowed_decimals || 1)) : 1"
                                               :inputmode="item.allow_decimals ? 'decimal' : 'numeric'"
                                               @change="setItemQty(index, $event.target.value, $event.target)"
                                               @keydown.enter.prevent="$event.target.blur()"
                                               @keydown.stop
                                               @click="$event.target.select()"
                                               class="w-16 text-center font-bold text-sm text-gray-800 bg-transparent border-0 focus:ring-1 focus:ring-primary-500 rounded px-1 py-0.5 [appearance:textfield] [&::-webkit-outer-spin-button]:appearance-none [&::-webkit-inner-spin-button]:appearance-none"
                                               aria-label="{{ __('app.quantity') }}">
                                        <span x-show="item.uom_name" class="text-xs font-medium text-gray-500 shrink-0" x-text="item.uom_name"></span>
                                    </div>
                                    <button @click="updateQty(index, 1)"
                                            :disabled="item.stock !== undefined && item.qty >= item.stock"
                                            :class="(item.stock !== undefined && item.qty >= item.stock) ? 'opacity-30 cursor-not-allowed text-gray-300' : 'text-gray-500 hover:text-primary-600 hover:bg-primary-50'"
                                            class="w-7 h-7 flex items-center justify-center rounded-md transition-colors"
                                            title="{{ __('pos.increase_qty') }}"><i class="ph ph-plus font-bold text-xs"></i></button>
                                </div>
                                <div class="flex items-center gap-2">
                                    <template x-if="item.priceType === 'wholesale' ? item.wholesale_is_price_negotiable : item.retail_is_price_negotiable">
                                        <button @click="promptItemDiscount(index)"
                                                class="flex items-center gap-1.5 text-[11px] font-bold text-warning-600 bg-warning-50 px-2.5 py-1.5 rounded-lg border border-warning-100 hover:bg-warning-100 transition-colors"
                                                :class="item.discountAmount > 0 ? 'bg-warning-100 border-warning-200' : ''"
                                                title="{{ __('pos.item_discount_tooltip') }}">
                                            <i class="ph ph-tag"></i>
                                            <span x-text="item.discountAmount > 0 ? (item.discountType === 'percentage' ? item.discountAmount + '% (' + currencySymbol + ' ' + (((item.priceType === 'wholesale' ? item.wholesale_price : item.retail_price) * (item.discountAmount/100)) * item.qty).toFixed(2) + ')' : currencySymbol + ' ' + (item.discountAmount * item.qty).toFixed(2)) : '{{ __('pos.discount_short') }}'"></span>
                                        </button>
                                    </template>
                                    <template x-if="!(item.priceType === 'wholesale' ? item.wholesale_is_price_negotiable : item.retail_is_price_negotiable)">
                                        <button disabled
                                                class="flex items-center gap-1 text-[10px] font-bold text-gray-400 bg-gray-100 px-2 py-1.5 rounded-lg border border-gray-200 opacity-60 cursor-not-allowed"
                                                title="{{ __('pos.non_negotiable') }}">
                                            <i class="ph ph-lock-simple text-xs"></i>
                                            <span>{{ __('pos.fixed_price') }}</span>
                                        </button>
                                    </template>
                                    <button @click="removeItem(index)"
                                            class="w-7 h-7 flex items-center justify-center text-gray-400 bg-gray-50 rounded-lg border border-gray-200 hover:text-danger-600 hover:bg-danger-50 hover:border-danger-200 transition-all shadow-sm group"
                                            title="{{ __('pos.delete_item') }}">
                                        <i class="ph ph-trash font-bold text-xs group-hover:scale-110 transition-transform"></i>
                                    </button>
                                </div>
                            </div>
                        </div>
                    </template>

                    <div x-show="cart.length === 0" class="flex flex-col items-center justify-center h-full text-gray-400" x-cloak>
                        <i class="ph ph-shopping-cart-simple text-5xl mb-3 opacity-20"></i>
                        <p class="text-sm font-medium">{{ __('pos.cart_empty') }}</p>
                    </div>
                </div>

                <!-- Cart Calculations Footer -->
                <div class="px-5 pt-3 pb-4 border-t border-gray-200 bg-gray-50/50 shrink-0">
                    <!-- Modals Buttons Row -->
                    <div class="grid grid-cols-2 gap-4 mb-4">
                        <button type="button"
                                @click="openGlobalDiscountModal()"
                                :disabled="cart.length === 0"
                                class="flex justify-between items-center bg-white border border-gray-200 rounded-lg p-2.5 text-sm font-semibold transition-colors text-start shadow-sm disabled:opacity-50 disabled:cursor-not-allowed"
                                :class="isGlobalDiscountViolated ? 'border-danger-400 bg-danger-50 ring-1 ring-danger-200 hover:border-danger-500' : (globalDiscountAmount > 0 ? 'border-primary-300 bg-primary-50/50 hover:border-primary-400' : 'hover:border-primary-300')">
                            <div class="flex items-center gap-1">
                                <span class="text-[11px] font-bold uppercase tracking-wide" :class="isGlobalDiscountViolated ? 'text-danger-700' : 'text-gray-500'">{{ __('pos.global_discount_btn') }}</span>
                                <span class="cursor-help" :class="isGlobalDiscountViolated ? 'text-danger-500 hover:text-danger-700' : 'text-gray-400 hover:text-gray-600'" title="{{ __('pos.global_discount_tooltip') }}">
                                    <i class="ph ph-info text-xs"></i>
                                </span>
                            </div>
                            <span class="font-bold" :class="isGlobalDiscountViolated ? 'text-danger-700' : 'text-gray-800'" x-text="globalDiscountAmount > 0 ? (globalDiscountType === 'percentage' ? globalDiscountAmount + '% (' + currencySymbol + ' ' + cartGlobalDiscount.toFixed(2) + ')' : currencySymbol + ' ' + parseFloat(globalDiscountAmount).toFixed(2)) : '{{ __('pos.add') }}'"></span>
                        </button>
                        <button @click="openShippingModal()" class="flex justify-between items-center bg-white border border-gray-200 rounded-lg p-2.5 text-sm font-semibold hover:border-primary-300 transition-colors text-start shadow-sm" :class="(shippingDestinationId || shippingCost > 0) ? 'border-primary-300 bg-primary-50/50' : ''">
                            <div class="flex items-center gap-1">
                                <span class="text-[11px] font-bold text-gray-500 uppercase tracking-wide">{{ __('pos.shipping') }}</span>
                                <span class="text-gray-400 hover:text-gray-600 cursor-help" title="{{ __('pos.shipping_tooltip') }}">
                                    <i class="ph ph-info text-xs"></i>
                                </span>
                            </div>
                            <span class="text-gray-800 font-bold" x-text="(shippingDestinationId || shippingCost > 0) ? currencySymbol + ' ' + parseFloat(shippingCost || 0).toFixed(2) : '{{ __('pos.add') }}'"></span>
                        </button>
                    </div>

                    <!-- Global Discount Violation Inline Warning -->
                    <button type="button"
                            x-show="isGlobalDiscountViolated"
                            @click="openGlobalDiscountModal()"
                            class="w-full mb-3 px-3 py-2 bg-danger-50 border border-danger-200 text-danger-700 rounded-lg text-[11px] font-bold flex items-center gap-2 text-start hover:bg-danger-100 transition-colors"
                            x-cloak>
                        <i class="ph ph-warning-circle text-sm shrink-0 text-danger-600"></i>
                        <span x-text="globalDiscountViolationMessage"></span>
                    </button>

                    <!-- Inactive Customer Inline Warning (Held Cart Rehydration) -->
                    <button type="button"
                            x-show="selectedCustomerId && !selectedCustomerIsActive"
                            @click="selectCustomer(null)"
                            class="w-full mb-3 px-3 py-2 bg-danger-50 border border-danger-200 text-danger-700 rounded-lg text-[11px] font-bold flex items-center gap-2 text-start hover:bg-danger-100 transition-colors"
                            x-cloak>
                        <i class="ph ph-warning-circle text-sm shrink-0 text-danger-600"></i>
                        <span>{{ __('pos.held_cart_customer_inactive_warning') }}</span>
                    </button>

                    <!-- Inactive Shipping Destination Inline Warning (Held Cart Rehydration) -->
                    <button type="button"
                            x-show="shippingDestinationId && !shippingDestinationIsActive"
                            @click="openShippingModal()"
                            class="w-full mb-3 px-3 py-2 bg-danger-50 border border-danger-200 text-danger-700 rounded-lg text-[11px] font-bold flex items-center gap-2 text-start hover:bg-danger-100 transition-colors"
                            x-cloak>
                        <i class="ph ph-warning-circle text-sm shrink-0 text-danger-600"></i>
                        <span>{{ __('pos.held_cart_shipping_destination_inactive_warning') }}</span>
                    </button>

                    <!-- Totals Grid Display -->
                    <div class="grid grid-cols-2 gap-2 mb-2 px-1 text-[11px] font-bold">
                        <!-- 1. Gross Items Total Before Discounts -->
                        <div class="bg-white border border-gray-200 rounded-lg p-2 flex justify-between items-center shadow-sm">
                            <div class="flex items-center gap-1">
                                <span class="text-gray-500 uppercase tracking-wider">{{ __('pos.items_before_discount') }}</span>
                                <span class="text-gray-400 hover:text-gray-600 cursor-help" title="{{ __('pos.items_before_discount_tooltip') }}">
                                    <i class="ph ph-info text-xs"></i>
                                </span>
                            </div>
                            <span class="text-gray-800 text-xs font-bold" x-text="currencySymbol + ' ' + cartSubtotal.toFixed(2)"></span>
                        </div>

                        <!-- 2. Extra Items / Adjustments (Dynamic Red/Blue) -->
                        <div class="rounded-lg p-2 flex justify-between items-center shadow-sm border transition-colors"
                            :class="extraItemsTotal < 0 ? 'bg-danger-50 border-danger-100' : 'bg-primary-50 border-primary-100'">
                            <div class="flex items-center gap-1">
                                <span class="uppercase tracking-wider" :class="extraItemsTotal < 0 ? 'text-danger-600' : 'text-primary-600'">{{ __('pos.extra_items_adjustments') }}</span>
                                <span class="cursor-help" :class="extraItemsTotal < 0 ? 'text-danger-400' : 'text-primary-400'" title="{{ __('pos.extra_items_tooltip') }}">
                                    <i class="ph ph-info text-xs"></i>
                                </span>
                            </div>
                            <span class="text-xs font-bold" :class="extraItemsTotal < 0 ? 'text-danger-700' : 'text-primary-700'"
                                x-text="(extraItemsTotal < 0 ? '-' + currencySymbol + ' ' + Math.abs(extraItemsTotal).toFixed(2) : (extraItemsTotal > 0 ? '+' : '') + currencySymbol + ' ' + extraItemsTotal.toFixed(2))"></span>
                        </div>

                        <!-- 3. Line Items Discount Total -->
                        <div class="bg-danger-50 border border-danger-100 rounded-lg p-2 flex justify-between items-center shadow-sm">
                            <div class="flex items-center gap-1">
                                <span class="text-danger-600 uppercase tracking-wider">{{ __('pos.line_items_discount') }}</span>
                                <span class="text-danger-400 hover:text-danger-600 cursor-help" title="{{ __('pos.line_items_discount_tooltip') }}">
                                    <i class="ph ph-info text-xs"></i>
                                </span>
                            </div>
                            <span class="text-danger-700 text-xs font-bold" x-text="'-' + currencySymbol + ' ' + cartItemsDiscountTotal.toFixed(2)"></span>
                        </div>

                        <!-- 4. Final Total Discounts -->
                        <div class="bg-danger-50 border border-danger-200 rounded-lg p-2 flex justify-between items-center shadow-sm">
                            <div class="flex items-center gap-1">
                                <span class="text-danger-700 uppercase tracking-wider font-extrabold">{{ __('pos.final_total_discount') }}</span>
                                <span class="text-danger-400 hover:text-danger-600 cursor-help" title="{{ __('pos.final_total_discount_tooltip') }}">
                                    <i class="ph ph-info text-xs"></i>
                                </span>
                            </div>
                            <span class="text-danger-800 text-sm font-extrabold" x-text="'-' + currencySymbol + ' ' + cartTotalDiscounts.toFixed(2)"></span>
                        </div>

                        <!-- 5. Grand Total (Full width, Green) -->
                        <div class="col-span-2 bg-success-50 border border-success-200 rounded-lg p-2.5 flex justify-between items-center shadow-sm ring-1 ring-success-500/20">
                            <div class="flex items-center gap-1.5">
                                <span class="text-success-700 uppercase tracking-wider font-extrabold">{{ __('pos.grand_total') }}</span>
                                <span class="text-success-500 hover:text-success-700 cursor-help" title="{{ __('pos.grand_total_tooltip') }}">
                                    <i class="ph ph-info text-xs"></i>
                                </span>
                            </div>
                            <span class="text-success-800 text-base font-black" x-text="currencySymbol + ' ' + cartTotal.toFixed(2)"></span>
                        </div>
                    </div>
                </div>
            </section>

            <!-- ================= RIGHT PANEL (Products - 60%) ================= -->
            <section class="w-3/5 flex flex-col bg-gray-50 relative z-10">

                <!-- Top Barcode Scan & Product Name Search Bar -->
                <div class="p-4 bg-white border-b border-gray-200 shrink-0 z-10">
                    <div class="flex flex-col sm:flex-row items-stretch sm:items-center gap-2.5">
                        <!-- Dedicated Barcode Scanner Input (F2) -->
                        <div class="relative flex-1">
                            <label for="barcodeInput" class="sr-only">{{ __('pos.scan_barcode_placeholder') }}</label>
                            <div class="absolute inset-y-0 start-0 ps-3.5 flex items-center pointer-events-none text-gray-400">
                                <span x-show="!isScanning" class="flex items-center">
                                    <i class="ph ph-barcode text-xl"></i>
                                </span>
                                <i class="ph ph-spinner animate-spin text-xl text-primary-600" x-show="isScanning" x-cloak></i>
                            </div>
                            <input type="text"
                                   id="barcodeInput"
                                   x-model="barcodeQuery"
                                   @keydown.enter="handleBarcodeEnter($event)"
                                   @keydown.escape="handleBarcodeEscape($event)"
                                   autocomplete="off"
                                   class="block w-full ps-11 pe-24 py-3 border border-gray-200 rounded-xl bg-gray-50/50 placeholder-gray-400 focus:outline-none focus:bg-white focus:border-primary-500 focus:ring-1 focus:ring-primary-500 transition-all text-sm font-mono font-medium shadow-inner"
                                   placeholder="{{ __('pos.scan_barcode_placeholder') }}">
                            <div class="absolute inset-y-0 end-0 pe-2 flex items-center gap-1">
                                <button type="button"
                                        x-show="barcodeQuery.length > 0"
                                        @click="clearBarcodeInput()"
                                        x-cloak
                                        aria-label="{{ __('pos.clear_barcode') }}"
                                        title="{{ __('pos.clear_barcode') }}"
                                        class="w-7 h-7 flex items-center justify-center rounded-lg text-gray-400 hover:text-gray-700 hover:bg-gray-200/70 transition-colors">
                                    <i class="ph ph-x text-sm font-bold"></i>
                                </button>
                                <button type="button"
                                        @click="triggerManualScanButton()"
                                        :disabled="!storeId || !barcodeQuery.trim()"
                                        title="{{ __('pos.scan_button_tooltip') }}"
                                        class="h-8 px-3 rounded-lg bg-primary-600 hover:bg-primary-700 text-white text-xs font-bold flex items-center gap-1 transition-colors shadow-sm disabled:opacity-40 disabled:cursor-not-allowed">
                                    <i class="ph ph-barcode text-sm"></i>
                                    <span>{{ __('pos.scan') }}</span>
                                </button>
                            </div>
                        </div>

                        <!-- Dedicated Product Name Search Input (F3) -->
                        <div class="relative flex-1">
                            <label for="searchInput" class="sr-only">{{ __('pos.search_by_name_placeholder') }}</label>
                            <div class="absolute inset-y-0 start-0 ps-3.5 flex items-center pointer-events-none text-gray-400">
                                <i class="ph ph-magnifying-glass text-xl" wire:loading.remove wire:target="search"></i>
                                <i class="ph ph-spinner animate-spin text-xl text-primary-600" wire:loading wire:target="search"></i>
                            </div>
                            <input type="text"
                                   id="searchInput"
                                   x-model="searchQuery"
                                   @input="handleSearchInput()"
                                   @keydown.enter.prevent="flushSearchImmediately()"
                                   @keydown.escape="handleSearchEscape($event)"
                                   autocomplete="off"
                                   class="block w-full ps-11 pe-10 py-3 border border-gray-200 rounded-xl bg-gray-50/50 placeholder-gray-400 focus:outline-none focus:bg-white focus:border-primary-500 focus:ring-1 focus:ring-primary-500 transition-all text-sm font-medium shadow-inner"
                                   placeholder="{{ __('pos.search_by_name_placeholder') }}">
                            <div class="absolute inset-y-0 end-0 pe-2 flex items-center">
                                <button type="button"
                                        x-show="searchQuery.length > 0 || Boolean($wire.search)"
                                        @click="clearSearchInput()"
                                        x-cloak
                                        aria-label="{{ __('pos.clear_search') }}"
                                        title="{{ __('pos.clear_search') }}"
                                        class="w-7 h-7 flex items-center justify-center rounded-lg text-gray-400 hover:text-gray-700 hover:bg-gray-200/70 transition-colors">
                                    <i class="ph ph-x text-sm font-bold"></i>
                                </button>
                            </div>
                        </div>

                        <!-- Compact Scanner Status Pill -->
                        <div x-show="storeId"
                             x-cloak
                             class="hidden sm:flex items-center gap-1.5 px-3 py-2 rounded-xl border text-[11px] font-bold shrink-0 transition-colors"
                             :class="isScanning ? 'bg-primary-50 border-primary-200 text-primary-700' : 'bg-emerald-50 border-emerald-200 text-emerald-700'">
                            <span class="w-2 h-2 rounded-full"
                                  :class="isScanning ? 'bg-primary-500 animate-ping' : 'bg-emerald-500'"></span>
                            <span x-show="!isScanning">{{ __('pos.scanner_ready') }}</span>
                            <span x-show="isScanning" x-cloak>{{ __('pos.scanning_barcode') }}</span>
                        </div>
                    </div>

                    <!-- Accessible Inline Scan Feedback Strip -->
                    <div role="status"
                         aria-live="polite"
                         x-show="scanFeedback"
                         x-transition.opacity.duration.150ms
                         x-cloak
                         @mouseenter="pauseScanFeedbackTimer()"
                         @mouseleave="resumeScanFeedbackTimer()"
                         class="mt-2 px-3 py-2 rounded-xl border text-xs font-bold flex items-center justify-between gap-2 shadow-sm"
                         :class="{
                             'bg-emerald-50 border-emerald-200 text-emerald-800': scanFeedback?.type === 'success',
                             'bg-amber-50 border-amber-200 text-amber-800': scanFeedback?.type === 'warning',
                             'bg-rose-50 border-rose-200 text-rose-800': scanFeedback?.type === 'error'
                         }">
                        <div class="flex items-center gap-2 min-w-0">
                            <i class="ph text-base shrink-0"
                               :class="{
                                   'ph-check-circle text-emerald-600': scanFeedback?.type === 'success',
                                   'ph-warning-circle text-amber-600': scanFeedback?.type === 'warning',
                                   'ph-x-circle text-rose-600': scanFeedback?.type === 'error'
                               }"></i>
                            <span class="truncate" x-text="scanFeedback?.message"></span>
                        </div>
                        <button type="button"
                                @click="clearScanFeedback()"
                                aria-label="{{ __('pos.cancel') }}"
                                class="p-0.5 rounded hover:bg-black/5 transition-colors shrink-0">
                            <i class="ph ph-x text-xs font-bold"></i>
                        </button>
                    </div>
                </div>

                <!-- Product Grid -->
                <div class="flex-1 overflow-y-auto p-5 relative">
                    <div wire:loading.class="opacity-50" class="transition-opacity duration-200">
                        <!-- Active Search Filter Strip -->
                        <div x-show="Boolean($wire.search)"
                             x-cloak
                             class="mb-4 px-3.5 py-2 rounded-xl bg-white border border-gray-200 shadow-sm flex items-center justify-between gap-3 text-xs">
                            <div class="flex items-center gap-2 min-w-0 text-gray-600">
                                <i class="ph ph-funnel text-primary-600 text-sm shrink-0"></i>
                                <span class="font-semibold shrink-0">{{ __('pos.filtering_by') }}</span>
                                <span class="font-mono font-bold text-gray-800 truncate" dir="auto" x-text="$wire.search"></span>
                            </div>
                            <button type="button"
                                    @click="clearSearchInput()"
                                    class="px-2.5 py-1 rounded-lg bg-primary-50 hover:bg-primary-100 border border-primary-200 text-primary-700 font-bold flex items-center gap-1 transition-colors shrink-0">
                                <i class="ph ph-x text-xs font-bold"></i>
                                <span>{{ __('pos.clear_search') }}</span>
                            </button>
                        </div>

                        @if($products->count() > 0)
                            <div class="grid grid-cols-2 md:grid-cols-3 xl:grid-cols-4 gap-4 pb-10">
                                @foreach($products as $product)
                                    @php
                                        $isInactive = ! ($product['is_active'] ?? true);
                                        $isOutOfStock = ($product['stock'] ?? 0) <= 0;
                                        $isUnavailable = $isInactive || $isOutOfStock;
                                        $cardClickHandler = $isInactive
                                            ? 'handleUnavailableCardClick(\'inactive\', '.Js::from($product['name']).')'
                                            : ($isOutOfStock
                                                ? 'handleUnavailableCardClick(\'out_of_stock\', '.Js::from($product['name']).')'
                                                : 'addToCart('.Js::from($product).'); focusBarcode()');
                                    @endphp
                                    <div class="bg-white rounded-2xl border border-gray-200 p-3 flex flex-col shadow-sm transition-all h-full {{ $isUnavailable ? 'opacity-60 cursor-not-allowed' : 'hover:shadow-md hover:border-primary-200 cursor-pointer group' }}"
                                         @click="{{ $cardClickHandler }}">
                                        <div class="aspect-square bg-gray-50 rounded-xl mb-3 overflow-hidden flex items-center justify-center border border-gray-100 relative">
                                            @if($isInactive)
                                                <span class="absolute top-2 start-2 bg-gray-700 text-white text-[10px] font-extrabold px-2 py-0.5 rounded-md shadow uppercase tracking-wider z-10">
                                                    {{ __('pos.inactive') }}
                                                </span>
                                            @elseif($isOutOfStock)
                                                <span class="absolute top-2 start-2 bg-danger-600 text-white text-[10px] font-extrabold px-2 py-0.5 rounded-md shadow uppercase tracking-wider z-10">
                                                    {{ __('pos.out_of_stock') }}
                                                </span>
                                            @endif

                                            @if($product['image'])
                                                <img src="{{ $product['image'] }}" alt="{{ $product['name'] }}" class="w-full h-full object-cover {{ $isUnavailable ? 'grayscale' : 'group-hover:scale-105 transition-transform duration-300' }}">
                                            @else
                                                <div class="w-12 h-12 rounded-full {{ $isUnavailable ? 'bg-gray-200 text-gray-400' : 'bg-primary-100 text-primary-500' }} flex items-center justify-center">
                                                    <i class="ph ph-cube text-2xl"></i>
                                                </div>
                                            @endif

                                            @if(!$isUnavailable)
                                                <!-- Add hover overlay -->
                                                <div class="absolute inset-0 bg-primary-600/10 opacity-0 group-hover:opacity-100 transition-opacity flex items-center justify-center">
                                                    <div class="w-10 h-10 bg-white rounded-full flex items-center justify-center text-primary-600 shadow-sm transform translate-y-2 group-hover:translate-y-0 transition-all">
                                                        <i class="ph ph-plus font-bold"></i>
                                                    </div>
                                                </div>
                                            @endif
                                        </div>

                                        <div class="mt-auto flex flex-col">
                                            <h3 class="text-sm font-bold text-gray-800 leading-tight mb-1 line-clamp-2" title="{{ $product['name'] }}">
                                                {{ $product['name'] }}
                                            </h3>
                                            <div class="text-[11px] font-semibold text-gray-400 mb-2 whitespace-nowrap overflow-hidden text-ellipsis flex items-center gap-1.5">
                                                <span>{{ __('pos.sku') }} {{ $product['barcodes'][0] ?? $product['id'] }}</span>
                                                <span>•</span>
                                                <span class="{{ $isOutOfStock ? 'text-danger-600 font-bold' : '' }}">{{ __('pos.stock') }}: {{ $product['stock'] }}</span>
                                            </div>

                                            <div class="flex justify-between items-center mt-1">
                                                <div class="text-base font-extrabold {{ $isUnavailable ? 'text-gray-400' : 'text-primary-600' }}" x-text="currencySymbol + ' ' + Number({{ $product['price'] }}).toFixed(2)"></div>
                                            </div>
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        @else
                            <!-- Empty State -->
                            <div class="flex flex-col items-center justify-center h-full text-gray-400 py-12">
                                @if(!$this->storeId)
                                    <i class="ph ph-warehouse text-4xl opacity-30 mb-3 block"></i>
                                    <div class="text-[15px] font-semibold">{{ __('pos.select_store_first') ?? 'Please select a store' }}</div>
                                @else
                                    <i class="ph ph-magnifying-glass text-4xl opacity-30 mb-3 block"></i>
                                    <div class="text-[15px] font-semibold mb-4">{{ __('pos.no_products_found') }}</div>
                                    @if(filled($this->search) || $this->categoryId)
                                        <button type="button"
                                                @click="resetCatalogFilters()"
                                                class="px-4 py-2 rounded-xl bg-primary-600 hover:bg-primary-700 text-white text-xs font-bold flex items-center gap-1.5 shadow-sm transition-colors">
                                            <i class="ph ph-arrows-counter-clockwise text-sm"></i>
                                            <span>{{ __('pos.show_all_products') }}</span>
                                        </button>
                                    @endif
                                @endif
                            </div>
                        @endif
                    </div>
                </div>

                <!-- Cart Issues Warning Banner (Blocks checkout if wholesale min or stock is violated) -->
                <div x-show="hasInvalidCartItems" class="px-6 py-2.5 bg-danger-50 border-t border-danger-200 text-danger-700 text-xs font-bold flex items-center justify-between shadow-inner" x-cloak>
                    <div class="flex items-center gap-2">
                        <i class="ph ph-warning-circle text-base shrink-0 animate-pulse text-danger-600"></i>
                        <span>{{ __('pos.resolve_cart_issues') }}</span>
                    </div>
                </div>

                <!-- Shift Required Banner (Blocks Pay Now when store requires an open shift) -->
                <div x-show="isCheckoutBlockedByShift && storeId" class="px-6 py-2.5 bg-amber-50 border-t border-amber-200 text-amber-900 text-xs font-bold flex items-center justify-between gap-3 shadow-inner" x-cloak>
                    <div class="flex items-center gap-2">
                        <i class="ph ph-lock-key text-base shrink-0 text-amber-700"></i>
                        <span>{{ __('cash_shift.register_closed_banner') }}</span>
                    </div>
                    @if ($this->canManageOwnShift)
                        <button type="button"
                                @click="openOpenShiftModal()"
                                class="shrink-0 bg-amber-600 hover:bg-amber-700 text-white px-3.5 py-1.5 rounded-lg text-xs font-bold shadow-sm transition-colors flex items-center gap-1.5">
                            <i class="ph ph-play-circle text-sm"></i>
                            <span>{{ __('cash_shift.open_shift') }}</span>
                        </button>
                    @endif
                </div>

                <!-- Bottom Pay Bar & Catalog Pagination -->
                <div class="relative bg-white border-t border-gray-200 shrink-0 flex items-center justify-between px-6 py-3.5 shadow-[0_-4px_15px_-3px_rgba(0,0,0,0.02)]">
                    <!-- Start: Catalog Pagination & Results Counter -->
                    <div class="flex items-center">
                        {{ $products->links('filament.pages.pos.catalog-pagination') }}
                    </div>

                    <!-- End: Checkout Settlement Actions -->
                    <div class="flex items-center gap-4">
                        <div class="text-end">
                            <p class="text-[10px] text-gray-400 font-bold uppercase tracking-wider mb-0.5">{{ __('pos.total_payable') }}</p>
                            <p class="text-2xl font-extrabold text-gray-800 leading-none tracking-tight" x-text="currencySymbol + ' ' + cartTotal.toFixed(2)"></p>
                        </div>
                        @if ($this->canHoldCart)
                            <button type="button"
                                    class="bg-amber-500 hover:bg-amber-600 text-white px-6 py-4 rounded-xl font-bold text-lg transition-all shadow-md hover:shadow-lg flex items-center gap-2 transform active:scale-[0.98] disabled:opacity-50 disabled:cursor-not-allowed"
                                    @click="openHoldModal()"
                                    :disabled="cart.length === 0 || isProcessing || hasInvalidCartItems"
                                    :title="hasInvalidCartItems ? '{{ __('pos.resolve_cart_issues') }}' : '{{ __('pos.hold_cart_tooltip', ['key' => $shortcuts['hold_cart']]) }}'">
                                <i class="ph ph-pause-circle text-xl" x-show="!isProcessing"></i>
                                <i class="ph ph-spinner animate-spin text-xl" x-show="isProcessing" x-cloak></i>
                                <span>{{ __('pos.hold_cart') }}</span>
                            </button>
                        @endif
                        @if ($this->canCheckout)
                            <button type="button"
                                    class="bg-primary-600 hover:bg-primary-700 text-white px-10 py-4 rounded-xl font-bold text-lg transition-all shadow-md hover:shadow-lg flex items-center gap-2 transform active:scale-[0.98] disabled:opacity-50 disabled:cursor-not-allowed"
                                    @click="openCheckoutModal()"
                                    :disabled="cart.length === 0 || isProcessing || hasInvalidCartItems || isCheckoutBlockedByShift"
                                    :title="hasInvalidCartItems ? '{{ __('pos.resolve_cart_issues') }}' : (isCheckoutBlockedByShift ? '{{ __('cash_shift.open_shift_to_checkout') }}' : '')">
                                <i class="ph-bold ph-check text-xl" x-show="!isProcessing"></i>
                                <i class="ph ph-spinner animate-spin text-xl" x-show="isProcessing" x-cloak></i>
                                {{ __('pos.pay_now') }}
                            </button>
                        @endif
                    </div>
                </div>
            </section>
        </main>

        <!-- ================= PAYMENT SUCCESS MODAL ================= -->
        <div x-show="showSuccessModal"
             class="fixed inset-0 bg-gray-900/50 z-50 flex items-center justify-center opacity-0 transition-opacity duration-300"
             :class="{'opacity-100 hidden': !showSuccessModal, 'opacity-100': showSuccessModal}"
             x-cloak
             x-transition:enter="transition ease-out duration-300"
             x-transition:enter-start="opacity-0"
             x-transition:enter-end="opacity-100"
             x-transition:leave="transition ease-in duration-200"
             x-transition:leave-start="opacity-100"
             x-transition:leave-end="opacity-0">

            <div class="bg-white rounded-2xl shadow-2xl w-full max-w-sm p-8 text-center transform scale-95 transition-transform duration-300"
                 :class="{'scale-100': showSuccessModal}"
                 @click.outside="closeSuccessModal()">
                <div class="w-20 h-20 bg-success-100 rounded-full flex items-center justify-center mx-auto mb-6 text-success-500">
                    <i class="ph ph-check-circle text-5xl"></i>
                </div>
                <h2 class="text-2xl font-bold text-gray-800 mb-2">
                    {{ __('pos.payment_successful') }}
                </h2>
                <p class="text-gray-500 mb-6">
                    {{ __('pos.invoice_num') }}<span x-text="completedInvoiceNumber" class="font-bold text-gray-800"></span> {{ __('pos.generated') }}
                </p>
                <p class="text-3xl font-extrabold text-gray-800 mb-8">
                    <span x-text="currencySymbol"></span><span x-text="completedInvoiceTotal.toFixed(2)"></span>
                </p>

                <button type="button"
                        class="w-full bg-gray-100 hover:bg-gray-200 text-gray-700 py-3 rounded-xl font-bold transition-colors"
                        @click="closeSuccessModal()">
                    {{ __('pos.new_sale') }}
                </button>
            </div>
        </div>
        <!-- Modals Container -->
        <div >
            <template x-teleport="body">
                <div>
                <!-- Item Discount Modal -->
                <div x-show="activeModal === 'itemDiscount'" class="fixed inset-0 bg-gray-900/50 z-[100] flex items-center justify-center" x-cloak>
                    <template x-if="activeModal === 'itemDiscount'">
                        <div class="bg-white rounded-xl shadow-xl w-full max-w-sm" @click.outside="closeModal()">
                            <div class="p-4 border-b border-gray-100 flex justify-between items-center bg-gray-50/50 rounded-t-xl">
                                <div>
                                    <h3 class="font-bold text-gray-800">{{ __('pos.item_discount') }}</h3>
                                    <p class="text-[10px] font-bold text-gray-500 mt-0.5"><span x-text="modalData.name || ''"></span></p>
                                </div>
                                <button @click="closeModal()" class="text-gray-400 hover:text-gray-600"><i class="ph ph-x text-lg"></i></button>
                            </div>

                            <!-- Not Negotiable Warning -->
                            <div x-show="!modalData.isNegotiable" class="p-4 bg-danger-50 text-danger-600 text-sm font-semibold text-center border-b border-danger-100">
                                <i class="ph ph-warning-circle text-lg mb-1 block"></i>
                                {{ __('pos.item_not_negotiable') }}
                            </div>

                            <!-- Error Message -->
                            <div x-show="modalData.error" class="mx-4 mt-4 p-3 bg-danger-50 text-danger-600 text-xs font-bold rounded-lg border border-danger-100 flex items-start gap-2">
                                <i class="ph ph-warning-circle text-base"></i>
                                <span x-text="modalData.error"></span>
                            </div>

                            <div class="p-4 space-y-4" :class="!modalData.isNegotiable ? 'opacity-50 pointer-events-none' : ''">

                                <!-- Unit Discount Notice Banner -->
                                <div class="flex items-start gap-2.5 p-3 bg-primary-50/70 border border-primary-100 rounded-xl text-primary-800 text-xs font-medium leading-relaxed">
                                    <i class="ph ph-info text-base shrink-0 text-primary-600 mt-0.5"></i>
                                    <span>{{ __('pos.unit_discount_notice') }}</span>
                                </div>

                                <!-- Financial Summary -->
                                <div class="bg-gray-50 p-3.5 rounded-xl border border-gray-200 space-y-2">
                                    <div class="flex justify-between items-center text-xs">
                                        <span class="text-gray-500 font-semibold">{{ __('pos.original_unit_price') }}</span>
                                        <span class="text-gray-800 font-bold" x-text="currencySymbol + ' ' + (modalData.unitPrice || 0).toFixed(2)"></span>
                                    </div>
                                    <div class="flex justify-between items-center text-xs">
                                        <span class="text-gray-500 font-semibold">{{ __('pos.min_allowed_price') }}</span>
                                        <span class="text-warning-600 font-bold" x-text="currencySymbol + ' ' + (modalData.minAllowed || 0).toFixed(2)"></span>
                                    </div>
                                    <div class="border-t border-gray-200 pt-2 flex justify-between items-center text-xs">
                                        <span class="text-gray-700 font-bold">{{ __('pos.final_unit_price') }}</span>
                                        <span class="text-primary-600 font-extrabold text-sm" x-text="currencySymbol + ' ' + Math.max(0, (modalData.unitPrice || 0) - itemModalCalculatedDiscount).toFixed(2)"></span>
                                    </div>
                                    <div class="border-t border-dashed border-gray-200 pt-1.5 flex justify-between items-center text-[11px] text-gray-500">
                                        <span>{{ __('pos.subtotal_before_discount') }} (<span x-text="(cart[modalData.index]?.qty || 1) + ' ' + (cart[modalData.index]?.uom_name || '{{ __('pos.each') }}')"></span>)</span>
                                        <span class="text-gray-800 font-bold" x-text="currencySymbol + ' ' + ((modalData.unitPrice || 0) * (cart[modalData.index]?.qty || 1)).toFixed(2)"></span>
                                    </div>
                                    <div class="flex justify-between items-center text-[11px] text-gray-500">
                                        <span>{{ __('pos.total_line_impact') }}</span>
                                        <span class="text-danger-600 font-bold" x-text="'- ' + currencySymbol + ' ' + (itemModalCalculatedDiscount * (cart[modalData.index]?.qty || 1)).toFixed(2)"></span>
                                    </div>
                                    <div class="border-t border-gray-200 pt-1.5 flex justify-between items-center text-xs">
                                        <span class="text-gray-800 font-bold">{{ __('pos.final_line_total') }}</span>
                                        <span class="text-primary-700 font-extrabold text-sm" x-text="currencySymbol + ' ' + (Math.max(0, (modalData.unitPrice || 0) - itemModalCalculatedDiscount) * (cart[modalData.index]?.qty || 1)).toFixed(2)"></span>
                                    </div>
                                </div>

                                <div>
                                    <label class="text-[11px] font-bold text-gray-500 uppercase tracking-wide">{{ __('pos.discount_type') }}</label>
                                    <div class="flex mt-1.5 border border-gray-200 rounded-lg overflow-hidden p-0.5 bg-gray-50">
                                        <button @click="modalData.type = 'percentage'; modalData.error = ''" :class="modalData.type === 'percentage' ? 'bg-white text-primary-600 font-bold shadow-sm' : 'text-gray-500'" class="flex-1 py-1.5 text-sm rounded-md transition-all">{{ __('pos.percentage') }}</button>
                                        <button @click="modalData.type = 'fixed'; modalData.error = ''" :class="modalData.type === 'fixed' ? 'bg-white text-primary-600 font-bold shadow-sm' : 'text-gray-500'" class="flex-1 py-1.5 text-sm rounded-md transition-all">{{ __('pos.fixed_amount') }}</button>
                                    </div>
                                </div>
                                <div>
                                    <div class="flex justify-between items-center mb-1">
                                        <label class="text-[11px] font-bold text-gray-500 uppercase tracking-wide">{{ __('pos.discount_amount') }}</label>
                                        <div class="flex items-center gap-2">
                                            <!-- Max Allowed Discount Badge (Switches dynamically between % and Currency) -->
                                            <span class="text-[10px] font-extrabold text-gray-700 bg-gray-100 px-2 py-0.5 rounded border border-gray-200"
                                                  x-text="modalData.type === 'percentage'
                                                      ? '{{ __('pos.max_allowed_discount', ['max' => '']) }}' + itemModalMaxPercentage.toFixed(2) + '%'
                                                      : '{{ __('pos.max_allowed_discount', ['max' => '']) }}' + Math.max(0, (modalData.unitPrice || 0) - (modalData.minAllowed || 0)).toFixed(2) + ' ' + currencySymbol">
                                            </span>
                                            <span class="text-[9px] font-bold text-primary-500 bg-primary-50 px-1.5 py-0.5 rounded">{{ __('pos.applied_per_unit') }}</span>
                                        </div>
                                    </div>
                                    <div class="relative mt-1.5 flex items-center">
                                        <input type="text" inputmode="decimal" x-model="modalData.amount" @input="modalData.error = ''" class="w-full border border-gray-200 rounded-lg py-2.5 text-sm font-bold outline-none focus:border-primary-500 focus:ring-1 focus:ring-primary-500 text-center" :class="modalData.type === 'fixed' ? 'ps-8 pe-4' : 'ps-4 pe-8'">

                                        <!-- Dynamic Symbol Positioning -->
                                        <span x-show="modalData.type === 'fixed'" class="absolute start-3 text-gray-400 text-sm font-bold" x-text="currencySymbol"></span>
                                        <span x-show="modalData.type === 'percentage'" class="absolute end-3 text-gray-400 text-sm font-bold">%</span>
                                    </div>
                                    <div x-show="modalData.type === 'percentage' && modalData.amount > 0" class="mt-1 text-center text-xs font-bold text-primary-600">
                                        = <span x-text="currencySymbol + ' ' + itemModalCalculatedDiscount.toFixed(2)"></span> {{ __('pos.discount_value') }}
                                    </div>
                                </div>
                            </div>
                            <div class="p-4 border-t border-gray-100 flex gap-2 bg-gray-50/50 rounded-b-xl">
                                <button @click="modalData.amount = 0; applyItemDiscount()" :disabled="!modalData.isNegotiable" class="flex-1 bg-white border border-gray-200 hover:bg-gray-50 text-gray-700 py-2.5 rounded-lg font-bold text-sm shadow-sm disabled:opacity-50">{{ __('pos.clear_discount') }}</button>
                                <button @click="applyItemDiscount()" :disabled="!modalData.isNegotiable" class="flex-1 bg-primary-600 hover:bg-primary-700 text-white py-2.5 rounded-lg font-bold text-sm shadow-sm disabled:opacity-50">{{ __('pos.apply_discount') }}</button>
                            </div>
                        </div>
                    </template>
                </div>

                <!-- Global Discount Modal -->
                <div x-show="activeModal === 'globalDiscount'" class="fixed inset-0 bg-gray-900/50 z-[100] flex items-center justify-center" x-cloak>
                    <template x-if="activeModal === 'globalDiscount'">
                        <div class="bg-white rounded-xl shadow-xl w-full max-w-sm" @click.outside="closeModal()">
                            <div class="p-4 border-b border-gray-100 flex justify-between items-center bg-gray-50/50 rounded-t-xl">
                                <h3 class="font-bold text-gray-800">{{ __('pos.global_discount') }}</h3>
                                <button @click="closeModal()" class="text-gray-400 hover:text-gray-600"><i class="ph ph-x text-lg"></i></button>
                            </div>

                            <!-- No Discount Room Warning -->
                            <div x-show="cartMaxGlobalDiscount <= 0" class="mx-4 mt-4 p-3 bg-warning-50 text-warning-700 text-xs font-bold rounded-lg border border-warning-200 flex items-start gap-2">
                                <i class="ph ph-info text-base shrink-0"></i>
                                <span>{{ __('pos.no_global_discount_room') }}</span>
                            </div>

                            <!-- Error Message -->
                            <div x-show="modalData.error" class="mx-4 mt-4 p-3 bg-danger-50 text-danger-600 text-xs font-bold rounded-lg border border-danger-100 flex items-start gap-2">
                                <i class="ph ph-warning-circle text-base"></i>
                                <span x-text="modalData.error"></span>
                            </div>

                            <div class="p-4 space-y-4">
                                <!-- Financial Summary -->
                                <div class="bg-gray-50 p-3.5 rounded-xl border border-gray-200 space-y-2">
                                    <div class="flex justify-between items-center text-xs">
                                        <span class="text-gray-500 font-semibold">{{ __('pos.gross_total') }}</span>
                                        <span class="text-gray-800 font-bold" x-text="currencySymbol + ' ' + cartSubtotal.toFixed(2)"></span>
                                    </div>
                                    <div x-show="cartItemsDiscountTotal > 0" class="flex justify-between items-center text-xs">
                                        <span class="text-gray-500 font-semibold">{{ __('pos.line_items_discount') }}</span>
                                        <span class="text-danger-600 font-bold" x-text="'- ' + currencySymbol + ' ' + cartItemsDiscountTotal.toFixed(2)"></span>
                                    </div>
                                    <div class="flex justify-between items-center text-xs">
                                        <span class="text-gray-500 font-semibold">{{ __('pos.min_allowed_total') }}</span>
                                        <span class="text-warning-600 font-bold" x-text="currencySymbol + ' ' + (modalData.minAllowedTotal || 0).toFixed(2)"></span>
                                    </div>
                                    <div class="border-t border-gray-200 pt-2 flex justify-between items-center text-xs">
                                        <span class="text-gray-700 font-bold">{{ __('pos.final_total_after_discount') }}</span>
                                        <span class="text-primary-600 font-extrabold text-sm" x-text="currencySymbol + ' ' + globalModalFinalTotal.toFixed(2)"></span>
                                    </div>
                                </div>

                                <div class="space-y-4" :class="cartMaxGlobalDiscount <= 0 ? 'opacity-50 pointer-events-none' : ''">
                                    <div>
                                        <label class="text-[11px] font-bold text-gray-500 uppercase tracking-wide">{{ __('pos.discount_type') }}</label>
                                        <div class="flex mt-1.5 border border-gray-200 rounded-lg overflow-hidden p-0.5 bg-gray-50">
                                            <button @click="modalData.type = 'percentage'; modalData.error = ''" :class="modalData.type === 'percentage' ? 'bg-white text-primary-600 font-bold shadow-sm' : 'text-gray-500'" class="flex-1 py-1.5 text-sm rounded-md transition-all">{{ __('pos.percentage') }}</button>
                                            <button @click="modalData.type = 'fixed'; modalData.error = ''" :class="modalData.type === 'fixed' ? 'bg-white text-primary-600 font-bold shadow-sm' : 'text-gray-500'" class="flex-1 py-1.5 text-sm rounded-md transition-all">{{ __('pos.fixed_amount') }}</button>
                                        </div>
                                    </div>
                                    <div>
                                        <div class="flex justify-between items-center mb-1">
                                            <label class="text-[11px] font-bold text-gray-500 uppercase tracking-wide">{{ __('pos.discount_amount') }}</label>
                                            <!-- Max Allowed Global Discount Badge (Switches dynamically between % and Currency) -->
                                            <span class="text-[10px] font-extrabold text-gray-700 bg-gray-100 px-2 py-0.5 rounded border border-gray-200"
                                                  x-text="modalData.type === 'percentage'
                                                      ? '{{ __('pos.max_allowed_discount', ['max' => '']) }}' + globalModalMaxPercentage.toFixed(2) + '%'
                                                      : '{{ __('pos.max_allowed_discount', ['max' => '']) }}' + Math.max(0, (modalData.subtotal || 0) - (modalData.minAllowedTotal || 0)).toFixed(2) + ' ' + currencySymbol">
                                            </span>
                                        </div>
                                        <div class="relative mt-1.5 flex items-center">
                                            <input type="text" inputmode="decimal" x-model="modalData.amount" @input="modalData.error = ''" class="w-full border border-gray-200 rounded-lg py-2.5 text-sm font-bold outline-none focus:border-primary-500 focus:ring-1 focus:ring-primary-500 text-center" :class="modalData.type === 'fixed' ? 'ps-8 pe-4' : 'ps-4 pe-8'">

                                            <span x-show="modalData.type === 'fixed'" class="absolute start-3 text-gray-400 text-sm font-bold" x-text="currencySymbol"></span>
                                            <span x-show="modalData.type === 'percentage'" class="absolute end-3 text-gray-400 text-sm font-bold">%</span>
                                        </div>
                                        <div x-show="modalData.type === 'percentage' && modalData.amount > 0" class="mt-1 text-center text-xs font-bold text-primary-600">
                                            = <span x-text="currencySymbol + ' ' + globalModalCalculatedDiscount.toFixed(2)"></span> {{ __('pos.discount_value') }}
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <div class="p-4 border-t border-gray-100 flex gap-2 bg-gray-50/50 rounded-b-xl">
                                <button @click="modalData.amount = 0; applyGlobalDiscount()" :disabled="cartMaxGlobalDiscount <= 0 && globalDiscountAmount <= 0" class="flex-1 bg-white border border-gray-200 hover:bg-gray-50 text-gray-700 py-2.5 rounded-lg font-bold text-sm shadow-sm disabled:opacity-50 disabled:cursor-not-allowed">{{ __('pos.clear_discount') }}</button>
                                <button @click="applyGlobalDiscount()" :disabled="cartMaxGlobalDiscount <= 0" class="flex-1 bg-primary-600 hover:bg-primary-700 text-white py-2.5 rounded-lg font-bold text-sm shadow-sm disabled:opacity-50 disabled:cursor-not-allowed">{{ __('pos.apply_discount') }}</button>
                            </div>
                        </div>
                    </template>
                </div>

                <!-- Shipping Modal -->
                <div x-show="activeModal === 'shipping'" class="fixed inset-0 bg-gray-900/50 z-[100] flex items-center justify-center" x-cloak>
                    <div class="bg-white rounded-xl shadow-xl w-full max-w-sm" @click.outside="closeModal()">
                            <div class="p-4 border-b border-gray-100 flex justify-between items-center bg-gray-50/50 rounded-t-xl">
                                <h3 class="font-bold text-gray-800">{{ __('pos.shipping') }}</h3>
                                <button @click="closeModal()" class="text-gray-400 hover:text-gray-600"><i class="ph ph-x text-lg"></i></button>
                            </div>
                            <div class="p-4 space-y-4">
                                <div x-show="modalData.error" class="p-3 bg-danger-50 text-danger-600 text-xs font-bold rounded-lg border border-danger-100 flex items-start gap-2" style="display: none;">
                                    <i class="ph ph-warning-circle text-base shrink-0"></i>
                                    <span x-text="modalData.error"></span>
                                </div>
                                <div>
                                    <div class="flex justify-between items-center mb-1">
                                        <label class="text-xs font-bold text-gray-500 uppercase">{{ __('pos.shipping_destination') }}</label>
                                        @if ($this->canCreateShippingDestination)
                                            <button type="button" @click="showNewDestinationForm = !showNewDestinationForm; modalData.clearErrors();" class="text-xs font-bold text-primary-600 hover:text-primary-700 flex items-center gap-1 transition-colors">
                                                <i class="ph ph-plus text-sm"></i>
                                                <span x-text="showNewDestinationForm ? '{{ __('pos.cancel') }}' : '{{ __('pos.new_destination') }}'"></span>
                                            </button>
                                        @endif
                                    </div>

                                    @if ($this->canCreateShippingDestination)
                                        <!-- Inline New Destination Form -->
                                        <div x-show="showNewDestinationForm" x-transition class="p-3 mb-3 bg-primary-50/60 border border-primary-200 rounded-xl space-y-2.5">
                                            <div class="text-xs font-bold text-primary-800">{{ __('pos.create_shipping_destination') }}</div>
                                            <div>
                                                <label class="text-[10px] font-bold text-gray-500 uppercase">{{ __('pos.destination_name') }}</label>
                                                <input type="text"
                                                       x-model="newDestination.name"
                                                       @input="modalData.clearFieldError('name')"
                                                       placeholder="{{ __('pos.enter_destination_name') }}"
                                                       class="mt-1 w-full border rounded-lg p-2 text-xs font-medium outline-none transition-colors bg-white"
                                                       :class="modalData.hasError('name') ? 'border-danger-400 bg-danger-50/20 focus:border-danger-500' : 'border-gray-200 focus:border-primary-500'">
                                                <template x-if="modalData.hasError('name')">
                                                    <div class="mt-1 space-y-0.5">
                                                        <template x-for="(errMsg, i) in modalData.getAllErrors('name')" :key="i">
                                                            <p class="text-[10px] text-danger-600 font-bold flex items-center gap-1">
                                                                <i class="ph ph-warning-circle"></i>
                                                                <span x-text="errMsg"></span>
                                                            </p>
                                                        </template>
                                                    </div>
                                                </template>
                                            </div>
                                            <div>
                                                <label class="text-[10px] font-bold text-gray-500 uppercase">{{ __('pos.default_cost') }}</label>
                                                <div class="relative mt-1 flex items-center">
                                                    <span class="absolute start-2.5 text-gray-400 text-xs font-bold" x-text="currencySymbol"></span>
                                                    <input type="text"
                                                           inputmode="decimal"
                                                           x-model="newDestination.cost"
                                                           @input="modalData.clearFieldError('cost')"
                                                           class="w-full border rounded-lg py-1.5 ps-7 pe-2 text-xs font-medium outline-none transition-colors bg-white"
                                                           :class="modalData.hasError('cost') ? 'border-danger-400 bg-danger-50/20 focus:border-danger-500' : 'border-gray-200 focus:border-primary-500'">
                                                </div>
                                                <template x-if="modalData.hasError('cost')">
                                                    <div class="mt-1 space-y-0.5">
                                                        <template x-for="(errMsg, i) in modalData.getAllErrors('cost')" :key="i">
                                                            <p class="text-[10px] text-danger-600 font-bold flex items-center gap-1">
                                                                <i class="ph ph-warning-circle"></i>
                                                                <span x-text="errMsg"></span>
                                                            </p>
                                                        </template>
                                                    </div>
                                                </template>
                                            </div>
                                            <button type="button" @click="saveNewDestination()" :disabled="!newDestination.name || isSavingDestination" class="w-full bg-primary-600 hover:bg-primary-700 disabled:opacity-50 text-white py-1.5 rounded-lg text-xs font-bold shadow-sm transition-colors flex items-center justify-center gap-1.5">
                                                <i class="ph ph-spinner animate-spin text-xs" x-show="isSavingDestination" x-cloak></i>
                                                {{ __('pos.save_destination') }}
                                            </button>
                                        </div>
                                    @endif

                                    <select id="shippingDestinationSelect"
                                        x-model="modalData.destinationId"
                                        x-init="$watch('activeModal', val => { if(val === 'shipping') setTimeout(() => { if ($el) $el.value = modalData.destinationId || ''; }, 50) }); $watch('modalData.destinationId', val => { if ($el && val !== undefined) $el.value = val || ''; })"
                                        @change="onShippingDestinationChange($event.target.value)"
                                        class="w-full border border-gray-200 rounded-lg p-2.5 text-sm outline-none focus:border-primary-500 focus:ring-1 focus:ring-primary-500 bg-white font-medium">
                                        <option value="">{{ __('pos.select_destination') }}</option>
                                        <template x-for="dest in $wire.shippingDestinationList" :key="dest.id">
                                            <option :value="String(dest.id)" :selected="String(modalData.destinationId) === String(dest.id)" x-text="dest.name + ' (' + currencySymbol + ' ' + parseFloat(dest.cost).toFixed(2) + ')'"></option>
                                        </template>
                                    </select>
                                </div>
                                <div>
                                    <label class="text-xs font-bold text-gray-500 uppercase">{{ __('pos.shipping_cost') }}</label>
                                    <div class="relative mt-1">
                                        <span class="absolute start-3 top-1/2 -translate-y-1/2 text-gray-400 text-sm font-bold" x-text="currencySymbol"></span>
                                        <input type="text" inputmode="decimal" x-model="modalData.cost" @input="modalData.error = ''" class="w-full border border-gray-200 rounded-lg ps-8 p-2.5 text-sm font-bold outline-none focus:border-primary-500 focus:ring-1 focus:ring-primary-500">
                                    </div>
                                </div>
                                <div>
                                    <label class="text-xs font-bold text-gray-500 uppercase">{{ __('pos.shipping_address') }}</label>
                                    <textarea x-model="modalData.address" rows="2" class="mt-1 w-full border border-gray-200 rounded-lg p-2.5 text-sm outline-none focus:border-primary-500 focus:ring-1 focus:ring-primary-500"></textarea>
                                </div>
                            </div>
                            <div class="p-4 border-t border-gray-100 flex gap-2 bg-gray-50/50 rounded-b-xl">
                                <button @click="modalData.cost = 0; modalData.destinationId = ''; modalData.address = ''; applyShipping()" class="flex-1 bg-white border border-gray-200 hover:bg-gray-50 text-gray-700 py-2.5 rounded-lg font-bold text-sm shadow-sm">{{ __('pos.clear_shipping') }}</button>
                                <button @click="applyShipping()" class="flex-1 bg-primary-600 hover:bg-primary-700 text-white py-2.5 rounded-lg font-bold text-sm shadow-sm">{{ __('pos.apply_shipping') }}</button>
                            </div>
                        </div>
                </div>

                <!-- Extra Items Modal -->
                <div x-show="activeModal === 'extraItems'" class="fixed inset-0 bg-gray-900/50 z-[100] flex items-center justify-center" x-cloak>
                    <template x-if="activeModal === 'extraItems'">
                        <div class="bg-white rounded-xl shadow-xl w-full max-w-2xl" @click.outside="closeModal()">
                            <div class="p-4 border-b border-gray-100 flex justify-between items-center">
                                <h3 class="font-bold text-gray-800">{{ __('pos.extra_items') }}</h3>
                                <button @click="closeModal()" class="text-gray-400 hover:text-gray-600"><i class="ph ph-x"></i></button>
                            </div>

                            <!-- Error Message -->
                            <div x-show="modalData.error" class="mx-4 mt-4 p-3 bg-danger-50 text-danger-600 text-xs font-bold rounded-lg border border-danger-100 flex items-start gap-2">
                                <i class="ph ph-warning-circle text-base shrink-0"></i>
                                <span x-text="modalData.error"></span>
                            </div>

                            <div class="flex">
                                <!-- Left: Form to add -->
                                <div class="w-1/2 p-4 border-e border-gray-100 space-y-4">
                                    <div>
                                        <div class="flex justify-between items-center mb-1">
                                            <label class="text-xs font-bold text-gray-500 uppercase">{{ __('pos.select_preset') }}</label>
                                            <span class="text-[10px] text-gray-400 font-semibold bg-gray-100 px-1.5 py-0.5 rounded">{{ __('pos.template_autofill_optional') }}</span>
                                        </div>
                                        <select x-model="modalData.newItem.presetId" @change="
                                            modalData.error = '';
                                            const p = extraItemPresets.find(pr => pr.id == $event.target.value);
                                            if(p && modalData.newItem) {
                                                modalData.newItem.name = p.name;
                                                modalData.newItem.amount = parseFloat(p.amount) || 0;
                                                modalData.newItem.action_type = p.action_type;
                                                modalData.newItem.notes = p.notes;
                                            }
                                        " class="mt-1 w-full border border-gray-200 rounded-lg p-2.5 text-sm outline-none focus:border-primary-500 focus:ring-1 focus:ring-primary-500 bg-white font-medium">
                                            <option value="">{{ __('pos.custom_item') }}</option>
                                            <template x-for="preset in extraItemPresets" :key="preset.id">
                                                <option :value="preset.id" x-text="preset.name + ' (' + (preset.action_type === 'addition' ? '+' : '-') + currencySymbol + ' ' + parseFloat(preset.amount).toFixed(2) + ')'"></option>
                                            </template>
                                        </select>
                                    </div>
                                    <div class="grid grid-cols-2 gap-2.5">
                                        <div class="col-span-2">
                                            <label class="text-xs font-bold text-gray-500 uppercase">{{ __('pos.item_name') }}</label>
                                            <input type="text" x-model="modalData.newItem.name" @input="modalData.error = ''" placeholder="{{ __('pos.item_name') }}" class="mt-1 w-full border border-gray-200 rounded-lg p-2.5 text-sm outline-none focus:border-primary-500 focus:ring-1 focus:ring-primary-500 bg-white">
                                        </div>
                                        <div>
                                            <label class="text-xs font-bold text-gray-500 uppercase">{{ __('pos.item_type') }}</label>
                                            <select x-model="modalData.newItem.action_type" class="mt-1 w-full border border-gray-200 rounded-lg p-2.5 text-sm outline-none focus:border-primary-500 focus:ring-1 focus:ring-primary-500 bg-white font-medium">
                                                <option value="addition">{{ __('pos.addition') }} (+)</option>
                                                <option value="subtraction">{{ __('pos.subtraction') }} (-)</option>
                                            </select>
                                        </div>
                                        <div>
                                            <label class="text-xs font-bold text-gray-500 uppercase">{{ __('pos.amount') }}</label>
                                            <div class="relative mt-1 flex items-center">
                                                <span class="absolute start-3 text-gray-400 text-sm font-bold" x-text="currencySymbol"></span>
                                                <input type="text" inputmode="decimal" x-model="modalData.newItem.amount" @input="modalData.error = ''" placeholder="0.00" class="w-full border border-gray-200 rounded-lg py-2.5 text-sm outline-none focus:border-primary-500 focus:ring-1 focus:ring-primary-500 text-center ps-8 pe-4 font-bold">
                                            </div>
                                        </div>
                                        <div class="col-span-2">
                                            <button @click="addExtraItem()" :disabled="!modalData.newItem?.name?.trim()" class="w-full bg-gray-800 hover:bg-gray-900 text-white py-2.5 rounded-lg font-bold disabled:opacity-50 mt-2 transition-all shadow-sm">{{ __('pos.add_extra_item') }}</button>
                                        </div>
                                    </div>
                                </div>

                                <!-- Right: List of added items -->
                                <div class="w-1/2 p-4 bg-gray-50 max-h-[350px] overflow-y-auto">
                                    <template x-for="(item, idx) in (modalData.items || [])" :key="idx">
                                        <div class="bg-white p-3 rounded-lg shadow-sm border border-gray-200 mb-2 flex justify-between items-center">
                                            <div>
                                                <div class="font-bold text-sm text-gray-800" x-text="item.name"></div>
                                                <div class="text-xs font-semibold" :class="item.action_type === 'addition' ? 'text-primary-600' : 'text-danger-600'">
                                                    <span x-text="item.action_type === 'addition' ? '+' : '-'"></span> <span x-text="currencySymbol"></span><span x-text="item.amount"></span>
                                                </div>
                                            </div>
                                            <button @click="removeExtraItem(idx)" class="text-gray-400 hover:text-danger-500 bg-gray-50 hover:bg-danger-50 p-2 rounded-lg transition-colors">
                                                <i class="ph ph-trash"></i>
                                            </button>
                                        </div>
                                    </template>
                                    <div x-show="!modalData.items || modalData.items.length === 0" class="text-center text-gray-400 py-10 text-sm">
                                        {{ __('pos.no_extra_items') }}
                                    </div>
                                </div>
                            </div>

                            <div class="p-4 border-t border-gray-100 flex justify-end">
                                <button @click="applyExtraItems()" class="bg-primary-600 hover:bg-primary-700 text-white px-8 py-2.5 rounded-lg font-bold">{{ __('pos.apply_and_close') }}</button>
                            </div>
                        </div>
                    </template>
                </div>

                <!-- Confirm Clear Cart Modal -->
                <div x-show="activeModal === 'confirmClearCart'" class="fixed inset-0 bg-gray-900/50 z-[100] flex items-center justify-center p-4" x-cloak>
                    <template x-if="activeModal === 'confirmClearCart'">
                        <div class="bg-white rounded-2xl shadow-xl w-full max-w-sm overflow-hidden" @click.outside="closeModal()">
                            <div class="p-6 text-center">
                                <div class="w-14 h-14 rounded-full bg-danger-50 text-danger-600 flex items-center justify-center mx-auto mb-4 border border-danger-100">
                                    <i class="ph ph-trash text-2xl font-bold"></i>
                                </div>
                                <h3 class="text-base font-extrabold text-gray-900 mb-2">{{ __('pos.clear_cart_title') }}</h3>
                                <p class="text-xs text-gray-500 leading-relaxed">{{ __('pos.clear_cart_message') }}</p>
                            </div>
                            <div class="p-4 bg-gray-50/70 border-t border-gray-100 flex gap-2.5">
                                <button @click="closeModal()" class="flex-1 bg-white border border-gray-200 hover:bg-gray-100 text-gray-700 py-2.5 rounded-xl font-bold text-xs shadow-sm transition-colors">{{ __('pos.cancel') }}</button>
                                <button @click="confirmAndClearCart()" class="flex-1 bg-danger-600 hover:bg-danger-700 text-white py-2.5 rounded-xl font-bold text-xs shadow-sm transition-colors">{{ __('pos.confirm_clear') }}</button>
                            </div>
                        </div>
                    </template>
                </div>

                <!-- New Customer Modal -->
                <div x-show="activeModal === 'newCustomer'" class="fixed inset-0 bg-gray-900/50 z-[100] flex items-center justify-center p-4" x-cloak>
                    <template x-if="activeModal === 'newCustomer'">
                        <div class="bg-white rounded-2xl shadow-xl w-full max-w-md overflow-hidden" @click.outside="closeModal()">
                            <div class="p-4 border-b border-gray-100 flex justify-between items-center bg-gray-50/50">
                                <div class="flex items-center gap-2">
                                    <div class="w-8 h-8 rounded-full bg-primary-50 text-primary-600 flex items-center justify-center font-bold">
                                        <i class="ph ph-user-plus text-base"></i>
                                    </div>
                                    <h3 class="font-bold text-gray-800">{{ __('pos.create_customer') }}</h3>
                                </div>
                                <button @click="closeModal()" class="text-gray-400 hover:text-gray-600"><i class="ph ph-x text-lg"></i></button>
                            </div>

                            <!-- Error Banner -->
                            <div x-show="modalData.error" class="mx-4 mt-4 p-3 bg-danger-50 text-danger-600 text-xs font-bold rounded-lg border border-danger-100 flex items-start gap-2">
                                <i class="ph ph-warning-circle text-base shrink-0"></i>
                                <span x-text="modalData.error"></span>
                            </div>

                            <div class="p-5 space-y-3.5">
                                <div>
                                    <label class="text-xs font-bold text-gray-600 uppercase tracking-wide">{{ __('pos.customer_name') }} <span class="text-danger-500">*</span></label>
                                    <input type="text"
                                           x-model="modalData.customer.name"
                                           @input="modalData.clearFieldError('name')"
                                           placeholder="{{ __('pos.customer_name') }}"
                                           class="mt-1 w-full border rounded-xl p-2.5 text-sm font-medium outline-none transition-colors bg-white"
                                           :class="modalData.hasError('name') ? 'border-danger-400 bg-danger-50/20 focus:border-danger-500' : 'border-gray-200 focus:border-primary-500 focus:ring-1 focus:ring-primary-500'">
                                    <template x-if="modalData.hasError('name')">
                                        <div class="mt-1 space-y-0.5">
                                            <template x-for="(errMsg, i) in modalData.getAllErrors('name')" :key="i">
                                                <p class="text-[10px] text-danger-600 font-bold flex items-center gap-1">
                                                    <i class="ph ph-warning-circle"></i>
                                                    <span x-text="errMsg"></span>
                                                </p>
                                            </template>
                                        </div>
                                    </template>
                                </div>
                                <div>
                                    <label class="text-xs font-bold text-gray-600 uppercase tracking-wide">{{ __('pos.customer_phone') }}</label>
                                    <input type="text"
                                           x-model="modalData.customer.phone"
                                           @input="modalData.clearFieldError('phone')"
                                           placeholder="{{ __('pos.customer_phone') }}"
                                           class="mt-1 w-full border rounded-xl p-2.5 text-sm font-medium outline-none transition-colors bg-white"
                                           :class="modalData.hasError('phone') ? 'border-danger-400 bg-danger-50/20 focus:border-danger-500' : 'border-gray-200 focus:border-primary-500 focus:ring-1 focus:ring-primary-500'">
                                    <template x-if="modalData.hasError('phone')">
                                        <div class="mt-1 space-y-0.5">
                                            <template x-for="(errMsg, i) in modalData.getAllErrors('phone')" :key="i">
                                                <p class="text-[10px] text-danger-600 font-bold flex items-center gap-1">
                                                    <i class="ph ph-warning-circle"></i>
                                                    <span x-text="errMsg"></span>
                                                </p>
                                            </template>
                                        </div>
                                    </template>
                                </div>
                                <div>
                                    <label class="text-xs font-bold text-gray-600 uppercase tracking-wide">{{ __('pos.customer_email') }}</label>
                                    <input type="email"
                                           x-model="modalData.customer.email"
                                           @input="modalData.clearFieldError('email')"
                                           placeholder="{{ __('pos.customer_email') }}"
                                           class="mt-1 w-full border rounded-xl p-2.5 text-sm font-medium outline-none transition-colors bg-white"
                                           :class="modalData.hasError('email') ? 'border-danger-400 bg-danger-50/20 focus:border-danger-500' : 'border-gray-200 focus:border-primary-500 focus:ring-1 focus:ring-primary-500'">
                                    <template x-if="modalData.hasError('email')">
                                        <div class="mt-1 space-y-0.5">
                                            <template x-for="(errMsg, i) in modalData.getAllErrors('email')" :key="i">
                                                <p class="text-[10px] text-danger-600 font-bold flex items-center gap-1">
                                                    <i class="ph ph-warning-circle"></i>
                                                    <span x-text="errMsg"></span>
                                                </p>
                                            </template>
                                        </div>
                                    </template>
                                </div>
                                <div>
                                    <label class="text-xs font-bold text-gray-600 uppercase tracking-wide">{{ __('pos.customer_address') }}</label>
                                    <textarea x-model="modalData.customer.address"
                                              @input="modalData.clearFieldError('address')"
                                              rows="2"
                                              placeholder="{{ __('pos.customer_address') }}"
                                              class="mt-1 w-full border rounded-xl p-2.5 text-sm font-medium outline-none transition-colors bg-white"
                                              :class="modalData.hasError('address') ? 'border-danger-400 bg-danger-50/20 focus:border-danger-500' : 'border-gray-200 focus:border-primary-500 focus:ring-1 focus:ring-primary-500'"></textarea>
                                    <template x-if="modalData.hasError('address')">
                                        <div class="mt-1 space-y-0.5">
                                            <template x-for="(errMsg, i) in modalData.getAllErrors('address')" :key="i">
                                                <p class="text-[10px] text-danger-600 font-bold flex items-center gap-1">
                                                    <i class="ph ph-warning-circle"></i>
                                                    <span x-text="errMsg"></span>
                                                </p>
                                            </template>
                                        </div>
                                    </template>
                                </div>
                            </div>

                            <div class="p-4 border-t border-gray-100 flex gap-2.5 bg-gray-50/50">
                                <button type="button" @click="closeModal()" class="flex-1 bg-white border border-gray-200 hover:bg-gray-100 text-gray-700 py-2.5 rounded-xl font-bold text-xs shadow-sm transition-colors">{{ __('pos.cancel') }}</button>
                                <button type="button" @click="saveNewCustomer()" :disabled="!modalData.customer?.name || isSavingCustomer" class="flex-1 bg-primary-600 hover:bg-primary-700 text-white py-2.5 rounded-xl font-bold text-xs shadow-sm transition-colors disabled:opacity-50 flex items-center justify-center gap-1.5">
                                    <i class="ph ph-spinner animate-spin text-sm" x-show="isSavingCustomer" x-cloak></i>
                                    <span>{{ __('pos.save_customer') }}</span>
                                </button>
                            </div>
                        </div>
                    </template>
                </div>

                <!-- ================= CHECKOUT SETTLEMENT MODAL ================= -->
                <div x-show="activeModal === 'checkout'" class="fixed inset-0 bg-gray-900/60 backdrop-blur-xs z-[100] flex items-center justify-center p-4" x-cloak>
                    <template x-if="activeModal === 'checkout'">
                        <div class="bg-white rounded-2xl shadow-2xl w-full max-w-lg overflow-hidden border border-gray-100 flex flex-col max-h-[90vh]"
                             @click.outside="closeModal()">
                            <!-- Modal Header -->
                            <div class="px-6 py-4 border-b border-gray-100 flex justify-between items-center bg-gray-50/70">
                                <div class="flex items-center gap-3">
                                    <div class="w-10 h-10 rounded-xl bg-primary-100 text-primary-600 flex items-center justify-center font-bold text-xl shadow-xs">
                                        <i class="ph ph-receipt"></i>
                                    </div>
                                    <div>
                                        <h3 class="font-extrabold text-gray-900 text-base leading-tight">{{ __('pos.checkout_title') }}</h3>
                                        <p class="text-xs text-gray-400 font-medium mt-0.5">
                                            <span x-text="cartItemCount"></span> {{ __('pos.items') }} • <span x-text="selectedCustomerName"></span>
                                        </p>
                                    </div>
                                </div>
                                <button type="button" @click="closeModal()" class="w-8 h-8 rounded-lg hover:bg-gray-200/60 text-gray-400 hover:text-gray-600 flex items-center justify-center transition-colors">
                                    <i class="ph ph-x text-lg"></i>
                                </button>
                            </div>

                            <!-- Modal Body -->
                            <div class="p-6 space-y-5 overflow-y-auto">
                                <!-- Total Payable Card -->
                                <div class="bg-linear-to-br from-primary-600 to-indigo-700 rounded-2xl p-5 text-white shadow-lg shadow-primary-500/20 flex items-center justify-between">
                                    <div>
                                        <span class="text-xs font-semibold text-primary-100 uppercase tracking-wider block mb-1">{{ __('pos.total_payable') }}</span>
                                        <div class="text-3xl font-black tracking-tight flex items-baseline gap-1">
                                            <span class="text-xl font-bold opacity-80" x-text="currencySymbol"></span>
                                            <span x-text="cartTotal.toFixed(2)"></span>
                                        </div>
                                    </div>
                                </div>

                                <!-- Payment Method Selector (Cash, Card, Split) -->
                                <div>
                                    <label class="text-xs font-bold text-gray-500 uppercase tracking-wider block mb-2">
                                        {{ __('pos.payment_method') }}
                                    </label>
                                    <div class="grid grid-cols-2 sm:grid-cols-3 gap-3">
                                        @php
                                            $posPaymentCards = [
                                                ['value' => 'cash', 'icon' => 'ph-money', 'title' => __('pos.payment_cash'), 'subtitle' => __('pos.pay_at_counter')],
                                                ['value' => 'card', 'icon' => 'ph-credit-card', 'title' => __('pos.payment_card'), 'subtitle' => __('pos.card_terminal')],
                                                ['value' => 'mobile_wallet', 'icon' => 'ph-device-mobile', 'title' => __('pos.payment_mobile_wallet'), 'subtitle' => __('pos.mobile_wallet_subtitle')],
                                                ['value' => 'instapay', 'icon' => 'ph-bank', 'title' => __('pos.payment_instapay'), 'subtitle' => __('pos.instapay_subtitle')],
                                            ];
                                        @endphp

                                        @foreach ($posPaymentCards as $paymentCard)
                                            <button type="button"
                                                    @click="selectCheckoutPaymentMethod('{{ $paymentCard['value'] }}')"
                                                    class="p-3.5 rounded-xl border-2 text-start transition-all relative flex flex-col justify-between min-h-24 cursor-pointer"
                                                    :class="checkoutModalData.paymentMethod === '{{ $paymentCard['value'] }}' ? 'border-primary-600 bg-primary-50/60 shadow-xs' : 'border-gray-200 hover:border-gray-300 bg-white'">
                                                <div class="flex items-center justify-between">
                                                    <span class="w-8 h-8 rounded-lg flex items-center justify-center text-lg transition-colors"
                                                          :class="checkoutModalData.paymentMethod === '{{ $paymentCard['value'] }}' ? 'bg-primary-600 text-white' : 'bg-gray-100 text-gray-600'">
                                                        <i class="ph {{ $paymentCard['icon'] }}"></i>
                                                    </span>
                                                    <i class="ph-fill ph-check-circle text-primary-600 text-lg" x-show="checkoutModalData.paymentMethod === '{{ $paymentCard['value'] }}'"></i>
                                                </div>
                                                <div class="mt-2">
                                                    <span class="font-bold text-sm text-gray-900 block leading-tight">{{ $paymentCard['title'] }}</span>
                                                    <span class="text-[11px] text-gray-400 font-medium leading-tight block mt-0.5">{{ $paymentCard['subtitle'] }}</span>
                                                </div>
                                            </button>
                                        @endforeach

                                        <!-- Split (Deferred: Advanced Payments Plan) -->
                                        <button type="button"
                                                disabled
                                                aria-disabled="true"
                                                title="{{ __('pos.coming_soon') }}"
                                                class="p-3.5 rounded-xl border-2 border-gray-200 bg-gray-50/70 opacity-60 cursor-not-allowed text-start relative flex flex-col justify-between min-h-24">
                                            <div class="flex items-center justify-between gap-2">
                                                <span class="w-8 h-8 rounded-lg flex items-center justify-center text-lg bg-gray-100 text-gray-400">
                                                    <i class="ph ph-arrows-split"></i>
                                                </span>
                                                <span class="text-[10px] font-bold uppercase tracking-wider px-2 py-0.5 rounded-full bg-amber-100 text-amber-700">
                                                    {{ __('pos.coming_soon') }}
                                                </span>
                                            </div>
                                            <div class="mt-2">
                                                <span class="font-bold text-sm text-gray-500 block leading-tight">{{ __('pos.payment_split') }}</span>
                                                <span class="text-[11px] text-gray-400 font-medium leading-tight block mt-0.5">{{ __('pos.multiple_methods') }}</span>
                                            </div>
                                        </button>
                                    </div>
                                </div>

                                <!-- Cash Settlement Breakdown -->
                                <div x-show="checkoutModalData.paymentMethod === 'cash'" class="space-y-4 pt-2 border-t border-gray-100" x-cloak>
                                    <div>
                                        <div class="flex items-center justify-between mb-1.5">
                                            <label class="text-xs font-bold text-gray-600 uppercase tracking-wide">
                                                {{ __('pos.amount_tendered') }}
                                            </label>
                                            <button type="button"
                                                    @click="setExactTendered()"
                                                    class="text-xs font-bold text-primary-600 hover:text-primary-700 bg-primary-50 hover:bg-primary-100 px-2.5 py-1 rounded-lg transition-colors cursor-pointer">
                                                {{ __('pos.exact_amount') }}
                                            </button>
                                        </div>
                                        <div class="relative">
                                            <span class="absolute inset-y-0 start-0 flex items-center ps-3.5 pointer-events-none text-gray-400 font-bold text-sm" x-text="currencySymbol"></span>
                                            <input type="number"
                                                   step="any"
                                                   min="0"
                                                   x-model.number="checkoutModalData.amountTendered"
                                                   class="w-full ps-9 pe-4 py-3 bg-gray-50 border-2 rounded-xl text-lg font-black text-gray-900 outline-none transition-colors"
                                                   :class="isCheckoutUnderpaid ? 'border-danger-400 bg-danger-50/20 focus:border-danger-500' : 'border-gray-200 focus:border-primary-500 focus:bg-white'"
                                                   placeholder="0.00" />
                                        </div>

                                        <!-- Quick Denominations -->
                                        <div class="flex flex-wrap gap-2 mt-2.5">
                                            <template x-for="denom in [5, 10, 20, 50, 100, 200]" :key="denom">
                                                <button type="button"
                                                        @click="addTenderedDenomination(denom)"
                                                        class="px-3 py-1 text-xs font-bold rounded-lg border border-gray-200 hover:border-primary-500 hover:text-primary-600 bg-white transition-colors cursor-pointer">
                                                    +<span x-text="denom"></span>
                                                </button>
                                            </template>
                                        </div>
                                    </div>

                                    <!-- Change Due & Shortage Badges -->
                                    <div class="grid grid-cols-2 gap-3">
                                        <div class="p-3.5 rounded-xl border transition-all"
                                             :class="changeDue > 0 ? 'bg-success-50/80 border-success-200 text-success-900' : 'bg-gray-50 border-gray-100 text-gray-400'">
                                            <span class="text-[11px] font-bold uppercase tracking-wider block mb-0.5">{{ __('pos.change_due') }}</span>
                                            <div class="text-xl font-black">
                                                <span class="text-sm font-bold opacity-80" x-text="currencySymbol"></span>
                                                <span x-text="changeDue.toFixed(2)"></span>
                                            </div>
                                        </div>

                                        <div class="p-3.5 rounded-xl border transition-all"
                                             :class="shortageAmount > 0 ? 'bg-danger-50/80 border-danger-200 text-danger-800' : 'bg-gray-50 border-gray-100 text-gray-400'">
                                            <span class="text-[11px] font-bold uppercase tracking-wider block mb-0.5">{{ __('pos.shortage_due') }}</span>
                                            <div class="text-xl font-black">
                                                <span class="text-sm font-bold opacity-80" x-text="currencySymbol"></span>
                                                <span x-text="shortageAmount.toFixed(2)"></span>
                                            </div>
                                        </div>
                                    </div>

                                    <!-- Insufficient Tender Warning -->
                                    <div x-show="isCheckoutUnderpaid" class="p-3 bg-danger-50 rounded-xl border border-danger-200 text-danger-700 text-xs font-bold flex items-center gap-2" x-cloak>
                                        <i class="ph ph-warning-circle text-base shrink-0"></i>
                                        <span>{{ __('pos.tendered_insufficient') }}</span>
                                    </div>
                                </div>

                                <!-- Non-Cash Settlement Confirmation Panels -->
                                @php
                                    $nonCashSettlementPanels = [
                                        ['value' => 'card', 'icon' => 'ph-credit-card', 'title' => __('pos.card_settlement_title'), 'helper' => __('pos.card_settlement_helper')],
                                        ['value' => 'mobile_wallet', 'icon' => 'ph-device-mobile', 'title' => __('pos.mobile_wallet_settlement_title'), 'helper' => __('pos.mobile_wallet_settlement_helper')],
                                        ['value' => 'instapay', 'icon' => 'ph-bank', 'title' => __('pos.instapay_settlement_title'), 'helper' => __('pos.instapay_settlement_helper')],
                                    ];
                                @endphp
                                @foreach ($nonCashSettlementPanels as $settlementPanel)
                                    <div x-show="checkoutModalData.paymentMethod === '{{ $settlementPanel['value'] }}'" class="space-y-3 pt-2 border-t border-gray-100" x-cloak>
                                        <div class="p-4 rounded-xl border border-primary-200 bg-primary-50/70 flex items-start gap-3">
                                            <div class="w-10 h-10 rounded-lg bg-primary-600 text-white flex items-center justify-center shrink-0">
                                                <i class="ph {{ $settlementPanel['icon'] }} text-xl"></i>
                                            </div>
                                            <div class="flex-1 min-w-0">
                                                <div class="flex items-center justify-between gap-2 mb-1">
                                                    <span class="text-xs font-extrabold text-primary-900 uppercase tracking-wide">{{ $settlementPanel['title'] }}</span>
                                                    <span class="text-base font-black text-primary-700" x-text="currencySymbol + ' ' + cartTotal.toFixed(2)"></span>
                                                </div>
                                                <p class="text-xs text-gray-700 leading-relaxed">{{ $settlementPanel['helper'] }}</p>
                                            </div>
                                        </div>
                                    </div>
                                @endforeach

                                @if ($this->canPrintReceipt)
                                    <!-- Thermal Print Option -->
                                    <div class="pt-2 border-t border-gray-100">
                                        <label class="flex items-center gap-3 p-3 rounded-xl border border-gray-200 hover:border-gray-300 bg-gray-50/50 cursor-pointer select-none transition-colors">
                                            <input type="checkbox"
                                                   x-model="checkoutModalData.printReceipt"
                                                   class="w-4 h-4 text-primary-600 rounded border-gray-300 focus:ring-primary-500">
                                            <div class="flex-1">
                                                <span class="text-xs font-bold text-gray-800 block">{{ __('pos.print_receipt') }}</span>
                                                <span class="text-[11px] text-gray-400">{{ __('pos.print_receipt_helper') }}</span>
                                            </div>
                                            <i class="ph ph-printer text-xl text-gray-500"></i>
                                        </label>
                                    </div>
                                @endif
                            </div>

                            <!-- Modal Footer -->
                            <div class="p-5 border-t border-gray-100 flex items-center gap-3 bg-gray-50/70">
                                <button type="button"
                                        @click="closeModal()"
                                        class="px-5 py-3 rounded-xl border border-gray-200 hover:bg-gray-100 text-gray-700 font-bold text-sm transition-colors cursor-pointer">
                                    {{ __('pos.cancel') }}
                                </button>
                                <button type="button"
                                        @click="submitCheckout()"
                                        :disabled="isCheckoutBlocked"
                                        class="flex-1 bg-primary-600 hover:bg-primary-700 text-white py-3 rounded-xl font-bold text-sm shadow-md hover:shadow-lg transition-all flex items-center justify-center gap-2 disabled:opacity-50 disabled:cursor-not-allowed transform active:scale-[0.99] cursor-pointer">
                                    <i class="ph ph-spinner animate-spin text-lg" x-show="isProcessing" x-cloak></i>
                                    <i class="ph ph-check-circle text-lg" x-show="!isProcessing"></i>
                                    <span>{{ __('pos.place_order') }}</span>
                                    <span class="text-primary-200 font-normal ms-1" x-show="!isProcessing" x-text="'(' + currencySymbol + ' ' + cartTotal.toFixed(2) + ')'"></span>
                                </button>
                            </div>
                        </div>
                    </template>
                </div>

                <!-- Hold Cart Modal -->
                <div x-show="activeModal === 'holdCart'" class="fixed inset-0 bg-gray-900/50 z-[100] flex items-center justify-center p-4" x-cloak>
                    <template x-if="activeModal === 'holdCart'">
                        <div class="bg-white rounded-2xl shadow-2xl w-full max-w-md overflow-hidden" @click.outside="closeModal()">
                            <div class="p-5 border-b border-gray-100 flex justify-between items-center bg-amber-50/70">
                                <div class="flex items-center gap-3">
                                    <div class="w-10 h-10 rounded-xl bg-amber-100 text-amber-600 flex items-center justify-center font-bold">
                                        <i class="ph ph-pause-circle text-2xl"></i>
                                    </div>
                                    <div>
                                        <h3 class="font-extrabold text-gray-800 text-base">{{ __('pos.hold_cart_title') }}</h3>
                                        <p class="text-xs text-gray-500">{{ __('pos.hold_cart_tooltip', ['key' => $shortcuts['hold_cart']]) }}</p>
                                    </div>
                                </div>
                                <button type="button" @click="closeModal()" class="w-8 h-8 rounded-lg text-gray-400 hover:text-gray-600 hover:bg-white flex items-center justify-center transition-colors">
                                    <i class="ph ph-x text-lg"></i>
                                </button>
                            </div>

                            <div class="p-6 space-y-4">
                                <div>
                                    <label for="holdReferenceInput" class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1.5">
                                        {{ __('pos.hold_reference_label') }}
                                    </label>
                                    <input type="text"
                                           id="holdReferenceInput"
                                           x-model="holdReferenceInput"
                                           maxlength="255"
                                           @keydown.enter.prevent="confirmHoldCart(false)"
                                           placeholder="{{ __('pos.hold_reference_placeholder') }}"
                                           class="w-full border border-gray-200 rounded-xl px-4 py-3 text-sm font-medium focus:outline-none focus:border-amber-500 focus:ring-1 focus:ring-amber-500 bg-gray-50/50">
                                    <p class="text-[11px] text-gray-400 mt-1.5">
                                        {{ __('pos.hold_reference_helper') }}
                                    </p>
                                </div>

                                <div class="p-3 bg-gray-50 rounded-xl border border-gray-200 flex justify-between items-center text-xs">
                                    <span class="text-gray-500">{{ __('pos.items') }}: <strong class="text-gray-800" x-text="cartItemCount"></strong></span>
                                    <span class="text-gray-500">{{ __('pos.total_payable') }}: <strong class="text-gray-800 text-sm font-extrabold" x-text="currencySymbol + ' ' + cartTotal.toFixed(2)"></strong></span>
                                </div>
                            </div>

                            <div class="p-4 border-t border-gray-100 bg-gray-50/60 flex items-center justify-end gap-2.5">
                                <button type="button"
                                        @click="closeModal()"
                                        class="px-4 py-2.5 rounded-xl border border-gray-200 hover:bg-gray-100 text-gray-700 font-bold text-xs transition-colors">
                                    {{ __('pos.cancel') }} (Esc)
                                </button>
                                @if ($this->canPrintReceipt)
                                    <button type="button"
                                            @click="confirmHoldCart(true)"
                                            :disabled="isProcessing"
                                            class="px-4 py-2.5 rounded-xl border border-amber-300 bg-amber-50 hover:bg-amber-100 text-amber-800 font-bold text-xs transition-colors flex items-center gap-1.5 shadow-sm">
                                        <i class="ph ph-printer text-base"></i>
                                        <span>{{ __('pos.hold_and_print') }}</span>
                                    </button>
                                @endif
                                <button type="button"
                                        @click="confirmHoldCart(false)"
                                        :disabled="isProcessing"
                                        class="px-5 py-2.5 rounded-xl bg-amber-500 hover:bg-amber-600 text-white font-bold text-xs transition-all flex items-center gap-1.5 shadow-md">
                                    <i class="ph ph-pause text-base" x-show="!isProcessing"></i>
                                    <i class="ph ph-spinner animate-spin text-base" x-show="isProcessing" x-cloak></i>
                                    <span>{{ __('pos.hold_only') }} (Enter)</span>
                                </button>
                            </div>
                        </div>
                    </template>
                </div>

                <!-- Held Carts List Modal -->
                <div x-show="activeModal === 'heldCarts'" class="fixed inset-0 bg-gray-900/50 z-[100] flex items-center justify-center p-4" x-cloak>
                    <template x-if="activeModal === 'heldCarts'">
                        <div class="bg-white rounded-2xl shadow-2xl w-full max-w-2xl max-h-[85vh] flex flex-col overflow-hidden" @click.outside="closeModal()">
                            <!-- Header -->
                            <div class="p-5 border-b border-gray-100 flex justify-between items-center bg-gray-50/60 shrink-0">
                                <div class="flex items-center gap-3">
                                    <div class="w-10 h-10 rounded-xl bg-amber-100 text-amber-600 flex items-center justify-center font-bold">
                                        <i class="ph ph-receipt text-2xl"></i>
                                    </div>
                                    <div>
                                        <div class="flex items-center gap-2">
                                            <h3 class="font-extrabold text-gray-800 text-lg">{{ __('pos.held_carts_modal_title') }}</h3>
                                            <span class="px-2 py-0.5 rounded-full bg-amber-100 text-amber-700 text-xs font-bold" x-text="heldInvoicesList.length"></span>
                                        </div>
                                        <p class="text-xs text-gray-400">{{ __('pos.search_held_carts') }}</p>
                                    </div>
                                </div>
                                <div class="flex items-center gap-2">
                                    <button type="button" @click="searchHeldInvoices()" class="w-8 h-8 rounded-lg text-gray-400 hover:text-gray-700 hover:bg-white flex items-center justify-center transition-colors" title="{{ __('pos.reset') }}">
                                        <i class="ph ph-arrows-clockwise text-lg" :class="isLoadingHeldInvoices ? 'animate-spin' : ''"></i>
                                    </button>
                                    <button type="button" @click="closeModal()" class="w-8 h-8 rounded-lg text-gray-400 hover:text-gray-700 hover:bg-white flex items-center justify-center transition-colors">
                                        <i class="ph ph-x text-lg"></i>
                                    </button>
                                </div>
                            </div>

                            <!-- Search Filter Bar -->
                            <div class="p-4 border-b border-gray-100 bg-white shrink-0">
                                <div class="relative">
                                    <i class="ph ph-magnifying-glass absolute start-3.5 top-1/2 -translate-y-1/2 text-gray-400 text-lg"></i>
                                    <input type="text"
                                           x-model="heldInvoicesSearch"
                                           @input.debounce.300ms="searchHeldInvoices()"
                                           placeholder="{{ __('pos.search_held_carts') }}"
                                           class="w-full border border-gray-200 rounded-xl ps-11 pe-10 py-2.5 text-sm font-medium focus:outline-none focus:border-amber-500 focus:ring-1 focus:ring-amber-500 bg-gray-50/50">
                                    <button x-show="heldInvoicesSearch" @click="clearHeldSearch()" class="absolute end-3 top-1/2 -translate-y-1/2 text-gray-400 hover:text-gray-600">
                                        <i class="ph ph-x-circle text-base"></i>
                                    </button>
                                </div>
                            </div>

                            <!-- Informational Hint Banner -->
                            <div class="px-4 py-2 bg-gray-50/80 border-b border-gray-100 shrink-0" x-show="!isLoadingHeldInvoices">
                                <!-- Idle Hint -->
                                <div x-show="!heldInvoicesSearch.trim()" class="flex items-center gap-2 text-xs text-gray-500">
                                    <i class="ph ph-info text-amber-500 text-sm shrink-0"></i>
                                    <span>{{ __('pos.showing_latest_held_carts_hint', ['count' => 50]) }}</span>
                                </div>
                                <!-- Searching Hint -->
                                <div x-show="heldInvoicesSearch.trim()" class="flex items-center justify-between text-xs text-gray-600">
                                    <div class="flex items-center gap-2 truncate">
                                        <i class="ph ph-magnifying-glass text-amber-500 text-sm shrink-0"></i>
                                        <span class="truncate" x-text="searchResultsHint"></span>
                                    </div>
                                    <button type="button" @click="clearHeldSearch()" class="text-amber-600 hover:text-amber-800 text-[11px] font-semibold shrink-0 ms-2">
                                        {{ __('pos.reset') }}
                                    </button>
                                </div>
                            </div>

                            <!-- List Body -->
                            <div class="flex-1 overflow-y-auto p-4 space-y-3 bg-gray-50/40">
                                <!-- Loading State -->
                                <div x-show="isLoadingHeldInvoices" class="py-12 text-center text-gray-400">
                                    <i class="ph ph-spinner animate-spin text-3xl mx-auto mb-2 text-amber-500"></i>
                                    <p class="text-sm font-medium">{{ __('pos.loading_products') }}</p>
                                </div>

                                <!-- Empty State -->
                                <div x-show="!isLoadingHeldInvoices && filteredHeldInvoices.length === 0" class="py-12 text-center text-gray-400">
                                    <div class="w-16 h-16 rounded-full bg-gray-100 flex items-center justify-center mx-auto mb-3 text-gray-300">
                                        <i class="ph ph-tray text-3xl"></i>
                                    </div>
                                    <h4 class="font-bold text-gray-700 text-sm mb-1">{{ __('pos.no_held_carts') }}</h4>
                                    <p class="text-xs text-gray-400 max-w-xs mx-auto">{{ __('pos.no_held_carts_desc') }}</p>
                                </div>

                                <!-- Cards -->
                                <template x-for="inv in filteredHeldInvoices" :key="inv.id">
                                    <div class="p-4 bg-white rounded-xl border border-gray-200 hover:border-amber-300 hover:shadow-md transition-all flex flex-col gap-3 group">
                                        <div class="flex items-start justify-between">
                                            <div class="space-y-1">
                                                <div class="flex items-center gap-2 flex-wrap">
                                                    <template x-if="inv.hold_reference">
                                                        <span class="px-2.5 py-0.5 rounded-lg bg-amber-100 text-amber-800 text-xs font-bold border border-amber-200" x-text="inv.hold_reference"></span>
                                                    </template>
                                                    <span class="font-mono text-xs font-extrabold text-gray-700" x-text="inv.invoice_number"></span>
                                                    <span class="text-xs text-gray-400" x-text="'• ' + inv.created_at_human"></span>
                                                </div>
                                                <div class="flex items-center gap-3 text-xs text-gray-600">
                                                    <span class="font-bold flex items-center gap-1">
                                                        <i class="ph ph-user text-gray-400"></i>
                                                        <span x-text="inv.customer_name"></span>
                                                    </span>
                                                    <span class="text-gray-300">|</span>
                                                    <span class="text-gray-400" x-text="inv.created_at_formatted"></span>
                                                </div>
                                            </div>
                                            <div class="text-end">
                                                <p class="text-base font-extrabold text-gray-900" x-text="currencySymbol + ' ' + inv.total_amount.toFixed(2)"></p>
                                                <p class="text-[11px] text-gray-400"><span x-text="inv.items_count"></span> {{ __('pos.items') }}</p>
                                            </div>
                                        </div>

                                        <!-- Item Summary Preview -->
                                        <div class="p-2 bg-gray-50 rounded-lg text-xs text-gray-500 font-medium truncate" x-text="inv.items_preview" :title="inv.items_preview"></div>

                                        <!-- Card Action Buttons -->
                                        <div class="flex items-center justify-between pt-1 border-t border-gray-100">
                                            <span class="text-[11px] text-gray-400 flex items-center gap-1">
                                                <i class="ph ph-identification-badge"></i>
                                                <span x-text="inv.cashier_name"></span>
                                            </span>
                                            <div class="flex items-center gap-2">
                                                @if ($this->canPrintReceipt)
                                                    <button type="button"
                                                            @click="printDraftSlip(inv.id)"
                                                            class="p-2 rounded-lg border border-gray-200 hover:bg-gray-100 text-gray-600 transition-colors flex items-center gap-1 text-xs font-bold"
                                                            title="{{ __('pos.print_slip') }}">
                                                        <i class="ph ph-printer text-base"></i>
                                                        <span class="hidden sm:inline">{{ __('pos.print_slip') }}</span>
                                                    </button>
                                                @endif
                                                @if ($this->canDiscardDraft)
                                                    <button type="button"
                                                            @click="confirmDiscardHeldCart(inv)"
                                                            class="p-2 rounded-lg border border-gray-200 hover:bg-danger-50 hover:text-danger-600 hover:border-danger-200 text-gray-400 transition-colors flex items-center justify-center text-xs"
                                                            title="{{ __('pos.discard_draft') }}">
                                                        <i class="ph ph-trash text-base"></i>
                                                    </button>
                                                @endif
                                                <button type="button"
                                                        @click="resumeHeldCart(inv.id)"
                                                        class="px-4 py-2 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-xs transition-all shadow-sm flex items-center gap-1.5">
                                                    <i class="ph ph-arrow-bend-up-left text-base"></i>
                                                    <span>{{ __('pos.resume_cart') }}</span>
                                                </button>
                                            </div>
                                        </div>
                                    </div>
                                </template>
                            </div>
                        </div>
                    </template>
                </div>

                <!-- Cart Conflict Modal -->
                <div x-show="activeModal === 'cartConflict'" class="fixed inset-0 bg-gray-900/50 z-[110] flex items-center justify-center p-4" x-cloak>
                    <template x-if="activeModal === 'cartConflict'">
                        <div class="bg-white rounded-2xl shadow-2xl w-full max-w-md overflow-hidden" @click.outside="closeModal()">
                            <div class="p-5 border-b border-gray-100 bg-amber-50 flex items-center gap-3">
                                <div class="w-10 h-10 rounded-xl bg-amber-100 text-amber-600 flex items-center justify-center font-bold shrink-0">
                                    <i class="ph ph-warning-circle text-2xl"></i>
                                </div>
                                <div>
                                    <h3 class="font-bold text-gray-800 text-base">{{ __('pos.cart_conflict_title') }}</h3>
                                    <p class="text-xs text-gray-500">{{ __('pos.cart_conflict_desc') }}</p>
                                </div>
                            </div>

                            <div class="p-5 space-y-3">
                                <button type="button"
                                        @click="conflictHoldActiveAndResume()"
                                        :disabled="isProcessing || hasInvalidCartItems"
                                        :title="hasInvalidCartItems ? '{{ __('pos.resolve_cart_issues') }}' : ''"
                                        class="w-full text-start p-3.5 rounded-xl border border-amber-200 bg-amber-50 hover:bg-amber-100 disabled:opacity-50 disabled:cursor-not-allowed transition-all flex items-center justify-between group">
                                    <div>
                                        <p class="font-bold text-sm text-amber-900">{{ __('pos.conflict_hold_active_and_resume') }}</p>
                                        <p class="text-xs text-amber-700">{{ __('pos.hold_cart_tooltip', ['key' => $shortcuts['hold_cart']]) }}</p>
                                    </div>
                                    <i class="ph ph-pause-circle text-xl text-amber-600 group-hover:scale-110 transition-transform"></i>
                                </button>

                                <button type="button"
                                        @click="conflictDiscardActiveAndResume()"
                                        :disabled="isProcessing"
                                        class="w-full text-start p-3.5 rounded-xl border border-danger-200 bg-danger-50 hover:bg-danger-100 disabled:opacity-50 disabled:cursor-not-allowed transition-all flex items-center justify-between group">
                                    <div>
                                        <p class="font-bold text-sm text-danger-900">{{ __('pos.conflict_discard_active_and_resume') }}</p>
                                        <p class="text-xs text-danger-700">{{ __('pos.clear') }}</p>
                                    </div>
                                    <i class="ph ph-trash text-xl text-danger-600 group-hover:scale-110 transition-transform"></i>
                                </button>
                            </div>

                            <div class="p-4 border-t border-gray-100 bg-gray-50 text-end">
                                <button type="button" @click="closeModal()" class="px-4 py-2 rounded-lg border border-gray-200 hover:bg-gray-100 text-gray-700 font-bold text-xs transition-colors">
                                    {{ __('pos.cancel') }}
                                </button>
                            </div>
                        </div>
                    </template>
                </div>

                <!-- Confirm Discard Modal -->
                <div x-show="activeModal === 'confirmDiscard'" class="fixed inset-0 bg-gray-900/50 z-[110] flex items-center justify-center p-4" x-cloak>
                    <template x-if="activeModal === 'confirmDiscard'">
                        <div class="bg-white rounded-2xl shadow-2xl w-full max-w-sm overflow-hidden" @click.outside="openModal('heldCarts')">
                            <div class="p-6 text-center">
                                <div class="w-14 h-14 rounded-full bg-danger-100 text-danger-600 flex items-center justify-center mx-auto mb-4">
                                    <i class="ph ph-warning text-3xl"></i>
                                </div>
                                <h3 class="font-bold text-gray-800 text-base mb-1">{{ __('pos.confirm_discard_draft_title') }}</h3>
                                <p class="text-xs text-gray-500 mb-6">{{ __('pos.confirm_discard_draft_desc') }}</p>
                                <div class="flex items-center gap-3">
                                    <button type="button" @click="openModal('heldCarts')" class="flex-1 py-2.5 rounded-xl border border-gray-200 hover:bg-gray-100 text-gray-700 font-bold text-xs transition-colors">
                                        {{ __('pos.cancel') }}
                                    </button>
                                    <button type="button" @click="executeDiscardDraft()" class="flex-1 py-2.5 rounded-xl bg-danger-600 hover:bg-danger-700 text-white font-bold text-xs transition-all shadow-md">
                                        {{ __('pos.discard_draft') }}
                                    </button>
                                </div>
                            </div>
                        </div>
                    </template>
                </div>

                <!-- Open Cash Shift Modal -->
                <div x-show="activeModal === 'openShift'" class="fixed inset-0 bg-gray-900/50 z-[100] flex items-center justify-center p-4" x-cloak>
                    <template x-if="activeModal === 'openShift'">
                        <div class="bg-white rounded-2xl shadow-2xl w-full max-w-md overflow-hidden" @click.outside="closeModal()">
                            <div class="p-4 border-b border-gray-100 flex justify-between items-center bg-gray-50/70">
                                <div class="flex items-center gap-2.5">
                                    <div class="w-9 h-9 rounded-xl bg-emerald-100 text-emerald-700 flex items-center justify-center">
                                        <i class="ph ph-vault text-xl"></i>
                                    </div>
                                    <div>
                                        <h3 class="font-bold text-gray-900 text-base">{{ __('cash_shift.open_shift') }}</h3>
                                        <p class="text-[11px] font-semibold text-gray-500" x-text="storeName"></p>
                                    </div>
                                </div>
                                <button type="button" @click="closeModal()" class="text-gray-400 hover:text-gray-600 p-1">
                                    <i class="ph ph-x text-lg"></i>
                                </button>
                            </div>

                            <form @submit.prevent="submitOpenShift()" class="p-5 space-y-4">
                                <div x-show="modalData.error" class="p-3 bg-danger-50 text-danger-700 text-xs font-bold rounded-xl border border-danger-200 flex items-start gap-2">
                                    <i class="ph ph-warning-circle text-base shrink-0"></i>
                                    <span x-text="modalData.error"></span>
                                </div>

                                <div>
                                    <label for="posOpeningFloatInput" class="block text-xs font-bold text-gray-700 mb-1.5">
                                        {{ __('cash_shift.opening_float') }} <span class="text-danger-600">*</span>
                                    </label>
                                    <div class="relative flex items-center">
                                        <span class="absolute start-3 text-gray-500 text-sm font-bold" x-text="currencySymbol"></span>
                                        <input id="posOpeningFloatInput"
                                               type="number"
                                               step="0.01"
                                               min="0"
                                               x-model="modalData.openingFloat"
                                               @input="modalData.clearFieldError('opening_float')"
                                               placeholder="0.00"
                                               class="w-full bg-white text-gray-900 border border-gray-300 rounded-xl ps-12 pe-4 py-2.5 text-sm font-bold outline-none focus:border-primary-500 focus:ring-2 focus:ring-primary-500/20"
                                               :class="modalData.hasError('opening_float') ? 'border-danger-500' : ''">
                                    </div>
                                    <p x-show="modalData.hasError('opening_float')" x-text="modalData.getError('opening_float')" class="text-xs font-semibold text-danger-600 mt-1"></p>
                                </div>

                                <div>
                                    <label for="posOpeningNotesInput" class="block text-xs font-bold text-gray-700 mb-1.5">
                                        {{ __('cash_shift.notes') }}
                                    </label>
                                    <textarea id="posOpeningNotesInput"
                                              rows="2"
                                              x-model="modalData.notes"
                                              @input="modalData.clearFieldError('notes')"
                                              placeholder="{{ __('cash_shift.notes_placeholder') }}"
                                              class="w-full bg-white text-gray-900 border border-gray-300 rounded-xl px-3.5 py-2 text-sm outline-none focus:border-primary-500 focus:ring-2 focus:ring-primary-500/20"
                                              :class="modalData.hasError('notes') ? 'border-danger-500' : ''"></textarea>
                                    <p x-show="modalData.hasError('notes')" x-text="modalData.getError('notes')" class="text-xs font-semibold text-danger-600 mt-1"></p>
                                </div>

                                <div class="pt-2 flex items-center gap-2.5">
                                    <button type="button" @click="closeModal()" class="flex-1 py-2.5 rounded-xl border border-gray-200 bg-white hover:bg-gray-50 text-gray-700 font-bold text-sm transition-colors">
                                        {{ __('pos.cancel') }}
                                    </button>
                                    <button type="submit" :disabled="isSavingShift" class="flex-1 py-2.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-sm shadow-sm transition-colors disabled:opacity-50 flex items-center justify-center gap-2">
                                        <i x-show="isSavingShift" class="ph ph-spinner animate-spin text-base"></i>
                                        <i x-show="!isSavingShift" class="ph ph-play-circle text-base"></i>
                                        <span>{{ __('cash_shift.open_shift') }}</span>
                                    </button>
                                </div>
                            </form>
                        </div>
                    </template>
                </div>

                <!-- Shift Drawer Modal (Tab 1: Cash Movements, Tab 2: Blind Close Shift + Post-Close Summary) -->
                <div x-show="activeModal === 'shiftDrawer'" class="fixed inset-0 bg-gray-900/50 z-[100] flex items-center justify-center p-4" x-cloak>
                    <template x-if="activeModal === 'shiftDrawer'">
                        <div class="bg-white rounded-2xl shadow-2xl w-full max-w-2xl overflow-hidden flex flex-col max-h-[90vh]" @click.outside="closeShiftDrawerModal()">
                            <!-- Modal Header -->
                            <div class="p-4 border-b border-gray-100 flex justify-between items-center bg-gray-50/80 shrink-0">
                                <div class="flex items-center gap-3">
                                    <div class="w-10 h-10 rounded-xl bg-primary-100 text-primary-700 flex items-center justify-center">
                                        <i class="ph ph-cash-register text-xl"></i>
                                    </div>
                                    <div>
                                        <h3 class="font-bold text-gray-900 text-base" x-text="shiftCloseResult ? '{{ __('cash_shift.shift_summary_title') }}' : '{{ __('cash_shift.shift_drawer') }}'"></h3>
                                        <div x-show="!shiftCloseResult && activeShift" class="flex flex-wrap items-center gap-2 text-[11px] font-semibold text-gray-600 mt-0.5">
                                            <span x-text="storeName"></span>
                                            <span>•</span>
                                            <span>{{ __('cash_shift.opened_at') }}: <span dir="ltr" class="inline-block" x-text="activeShift?.opened_at_formatted"></span></span>
                                            <span>•</span>
                                            <span class="text-primary-700 font-bold">{{ __('cash_shift.opening_float') }}: <span x-text="currencySymbol + ' ' + Number(activeShift?.opening_float || 0).toFixed(2)"></span></span>
                                        </div>
                                    </div>
                                </div>
                                <button type="button" @click="closeShiftDrawerModal()" class="text-gray-400 hover:text-gray-600 p-1">
                                    <i class="ph ph-x text-lg"></i>
                                </button>
                            </div>

                            <!-- Post-Close Result View -->
                            <template x-if="shiftCloseResult">
                                <div class="p-6 overflow-y-auto space-y-5">
                                    <template x-if="!shiftCloseResult.show_summary">
                                        <div class="text-center py-6 space-y-3">
                                            <div class="w-16 h-16 rounded-full bg-emerald-100 text-emerald-600 flex items-center justify-center mx-auto">
                                                <i class="ph ph-check-circle text-4xl"></i>
                                            </div>
                                            <h4 class="text-lg font-extrabold text-gray-900">{{ __('cash_shift.count_submitted_blind_title') }}</h4>
                                            <p class="text-sm text-gray-600 max-w-md mx-auto">{{ __('cash_shift.count_submitted_blind_body') }}</p>
                                        </div>
                                    </template>

                                    <template x-if="shiftCloseResult.show_summary && shiftCloseResult.summary">
                                        <div class="space-y-4">
                                            <div class="grid grid-cols-2 sm:grid-cols-4 gap-3">
                                                <div class="p-3 rounded-xl bg-gray-50 border border-gray-200">
                                                    <p class="text-[11px] font-bold text-gray-500">{{ __('cash_shift.opening_float') }}</p>
                                                    <p class="text-base font-extrabold text-gray-900 mt-1" x-text="currencySymbol + ' ' + Number(shiftCloseResult.summary.opening_float || 0).toFixed(2)"></p>
                                                </div>
                                                <div class="p-3 rounded-xl bg-blue-50 border border-blue-200">
                                                    <p class="text-[11px] font-bold text-blue-800">{{ __('cash_shift.expected_cash') }}</p>
                                                    <p class="text-base font-extrabold text-blue-900 mt-1" x-text="currencySymbol + ' ' + Number(shiftCloseResult.summary.expected_cash || 0).toFixed(2)"></p>
                                                </div>
                                                <div class="p-3 rounded-xl bg-gray-50 border border-gray-200">
                                                    <p class="text-[11px] font-bold text-gray-500">{{ __('cash_shift.actual_cash') }}</p>
                                                    <p class="text-base font-extrabold text-gray-900 mt-1" x-text="currencySymbol + ' ' + Number(shiftCloseResult.summary.actual_cash || 0).toFixed(2)"></p>
                                                </div>
                                                <div class="p-3 rounded-xl border"
                                                     :class="(shiftCloseResult.summary.variance || 0) < 0 ? 'bg-rose-50 border-rose-200' : ((shiftCloseResult.summary.variance || 0) > 0 ? 'bg-amber-50 border-amber-200' : 'bg-emerald-50 border-emerald-200')">
                                                    <p class="text-[11px] font-bold"
                                                       :class="(shiftCloseResult.summary.variance || 0) < 0 ? 'text-rose-800' : ((shiftCloseResult.summary.variance || 0) > 0 ? 'text-amber-800' : 'text-emerald-800')">
                                                        {{ __('cash_shift.variance') }}
                                                    </p>
                                                    <p class="text-base font-extrabold mt-1"
                                                       :class="(shiftCloseResult.summary.variance || 0) < 0 ? 'text-rose-900' : ((shiftCloseResult.summary.variance || 0) > 0 ? 'text-amber-900' : 'text-emerald-900')"
                                                       x-text="currencySymbol + ' ' + Number(shiftCloseResult.summary.variance || 0).toFixed(2)">
                                                    </p>
                                                </div>
                                            </div>

                                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                                <div class="p-4 rounded-xl bg-gray-50 border border-gray-200 space-y-2 text-xs">
                                                    <h5 class="font-extrabold text-gray-800 uppercase tracking-wide text-[11px] mb-2">{{ __('cash_shift.payment_breakdown') }}</h5>
                                                    <div class="flex justify-between"><span class="text-gray-600">{{ __('cash_shift.cash_sales') }}</span><span class="font-bold text-emerald-700" x-text="currencySymbol + ' ' + Number(shiftCloseResult.summary.cash_sales || 0).toFixed(2)"></span></div>
                                                    <div class="flex justify-between"><span class="text-gray-600">{{ __('cash_shift.card_sales') }}</span><span class="font-bold text-gray-900" x-text="currencySymbol + ' ' + Number(shiftCloseResult.summary.card_sales || 0).toFixed(2)"></span></div>
                                                    <div class="flex justify-between"><span class="text-gray-600">{{ __('cash_shift.mobile_wallet_sales') }}</span><span class="font-bold text-gray-900" x-text="currencySymbol + ' ' + Number(shiftCloseResult.summary.mobile_wallet_sales || 0).toFixed(2)"></span></div>
                                                    <div class="flex justify-between"><span class="text-gray-600">{{ __('cash_shift.instapay_sales') }}</span><span class="font-bold text-gray-900" x-text="currencySymbol + ' ' + Number(shiftCloseResult.summary.instapay_sales || 0).toFixed(2)"></span></div>
                                                    <div class="pt-2 border-t border-gray-200 flex justify-between font-extrabold text-gray-900">
                                                        <span>{{ __('cash_shift.total_sales') }} (<span x-text="shiftCloseResult.summary.invoices_count"></span>)</span>
                                                        <span x-text="currencySymbol + ' ' + Number(shiftCloseResult.summary.total_sales || 0).toFixed(2)"></span>
                                                    </div>
                                                </div>

                                                <div class="p-4 rounded-xl bg-gray-50 border border-gray-200 space-y-2 text-xs">
                                                    <h5 class="font-extrabold text-gray-800 uppercase tracking-wide text-[11px] mb-2">{{ __('cash_shift.movements_breakdown') }}</h5>
                                                    <div class="flex justify-between"><span class="text-gray-600">{{ __('cash_shift.type_cash_in') }}</span><span class="font-bold text-emerald-700" x-text="'+ ' + currencySymbol + ' ' + Number(shiftCloseResult.summary.cash_in || 0).toFixed(2)"></span></div>
                                                    <div class="flex justify-between"><span class="text-gray-600">{{ __('cash_shift.type_cash_drop') }}</span><span class="font-bold text-rose-700" x-text="'- ' + currencySymbol + ' ' + Number(shiftCloseResult.summary.cash_drop || 0).toFixed(2)"></span></div>
                                                    <div class="flex justify-between"><span class="text-gray-600">{{ __('cash_shift.type_petty_cash_out') }}</span><span class="font-bold text-rose-700" x-text="'- ' + currencySymbol + ' ' + Number(shiftCloseResult.summary.petty_cash_out || 0).toFixed(2)"></span></div>
                                                    <div class="flex justify-between"><span class="text-gray-600">{{ __('cash_shift.type_cash_refund') }}</span><span class="font-bold text-rose-700" x-text="'- ' + currencySymbol + ' ' + Number(shiftCloseResult.summary.cash_refund || 0).toFixed(2)"></span></div>
                                                </div>
                                            </div>

                                            <div class="p-4 rounded-xl bg-gray-50 border border-gray-200 space-y-2 text-xs">
                                                <h5 class="font-extrabold text-gray-800 uppercase tracking-wide text-[11px] mb-2">{{ __('cash_shift.returns_breakdown') }}</h5>
                                                <div class="grid grid-cols-1 sm:grid-cols-2 gap-x-6 gap-y-2">
                                                    <div class="flex justify-between"><span class="text-gray-600">{{ __('cash_shift.cash_refund_drawer') }}</span><span class="font-bold text-rose-700" x-text="'- ' + currencySymbol + ' ' + Number(shiftCloseResult.summary.cash_refund_drawer || 0).toFixed(2)"></span></div>
                                                    <div class="flex justify-between"><span class="text-gray-600">{{ __('cash_shift.cash_refund_store_safe') }}</span><span class="font-bold text-gray-900" x-text="currencySymbol + ' ' + Number(shiftCloseResult.summary.cash_refund_store_safe || 0).toFixed(2)"></span></div>
                                                    <div class="flex justify-between"><span class="text-gray-600">{{ __('cash_shift.card_refunds') }}</span><span class="font-bold text-gray-900" x-text="currencySymbol + ' ' + Number(shiftCloseResult.summary.card_refunds || 0).toFixed(2)"></span></div>
                                                    <div class="flex justify-between"><span class="text-gray-600">{{ __('cash_shift.mobile_wallet_refunds') }}</span><span class="font-bold text-gray-900" x-text="currencySymbol + ' ' + Number(shiftCloseResult.summary.mobile_wallet_refunds || 0).toFixed(2)"></span></div>
                                                    <div class="flex justify-between"><span class="text-gray-600">{{ __('cash_shift.instapay_refunds') }}</span><span class="font-bold text-gray-900" x-text="currencySymbol + ' ' + Number(shiftCloseResult.summary.instapay_refunds || 0).toFixed(2)"></span></div>
                                                </div>
                                                <div class="pt-2 border-t border-gray-200 flex justify-between font-extrabold text-gray-900">
                                                    <span>{{ __('cash_shift.total_refunds') }} (<span x-text="shiftCloseResult.summary.returns_count || 0"></span>)</span>
                                                    <span class="text-rose-700" x-text="'- ' + currencySymbol + ' ' + Number(shiftCloseResult.summary.total_refunds || 0).toFixed(2)"></span>
                                                </div>
                                            </div>
                                        </div>
                                    </template>

                                    <div class="pt-2">
                                        <button type="button" @click="closeShiftDrawerModal()" class="w-full py-2.5 rounded-xl bg-primary-600 hover:bg-primary-700 text-white font-bold text-sm shadow-sm transition-colors">
                                            {{ __('cash_shift.done') }}
                                        </button>
                                    </div>
                                </div>
                            </template>

                            <!-- Active Shift Tabs -->
                            <template x-if="!shiftCloseResult">
                                <div class="flex flex-col overflow-hidden">
                                    <!-- Tab Bar -->
                                    <div class="px-5 pt-3 border-b border-gray-200 flex gap-2 bg-white shrink-0">
                                        <button type="button"
                                                @click="shiftDrawerTab = 'movements'; modalData.clearErrors()"
                                                class="px-4 py-2 text-xs font-bold rounded-t-xl border-b-2 transition-colors flex items-center gap-1.5"
                                                :class="shiftDrawerTab === 'movements' ? 'border-primary-600 text-primary-700 bg-primary-50/50' : 'border-transparent text-gray-500 hover:text-gray-700'">
                                            <i class="ph ph-arrows-left-right text-sm"></i>
                                            <span>{{ __('cash_shift.tab_cash_movements') }}</span>
                                        </button>
                                        <button type="button"
                                                @click="shiftDrawerTab = 'close'; modalData.clearErrors()"
                                                class="px-4 py-2 text-xs font-bold rounded-t-xl border-b-2 transition-colors flex items-center gap-1.5"
                                                :class="shiftDrawerTab === 'close' ? 'border-rose-600 text-rose-700 bg-rose-50/50' : 'border-transparent text-gray-500 hover:text-gray-700'">
                                            <i class="ph ph-lock text-sm"></i>
                                            <span>{{ __('cash_shift.tab_close_shift') }}</span>
                                        </button>
                                    </div>

                                    <!-- Tab 1: Cash Movements -->
                                    <div x-show="shiftDrawerTab === 'movements'" class="p-5 overflow-y-auto space-y-5">
                                        <form @submit.prevent="submitCashMovement()" class="space-y-4">
                                            <div x-show="modalData.error" class="p-3 bg-danger-50 text-danger-700 text-xs font-bold rounded-xl border border-danger-200 flex items-start gap-2">
                                                <i class="ph ph-warning-circle text-base shrink-0"></i>
                                                <span x-text="modalData.error"></span>
                                            </div>

                                            <!-- 4 Movement Type Selector Cards -->
                                            <div>
                                                <label class="block text-xs font-bold text-gray-700 mb-2">{{ __('cash_shift.movement_type') }}</label>
                                                <div class="grid grid-cols-2 sm:grid-cols-4 gap-2">
                                                    @foreach (\App\Enums\CashMovementType::cases() as $movementType)
                                                        <button type="button"
                                                                @click="modalData.movementType = '{{ $movementType->value }}'; modalData.clearFieldError('type')"
                                                                class="p-2.5 rounded-xl border text-start transition-all flex flex-col gap-1"
                                                                :class="modalData.movementType === '{{ $movementType->value }}'
                                                                    ? '{{ $movementType->isInflow() ? 'border-emerald-500 bg-emerald-50 ring-2 ring-emerald-500/20 text-emerald-900' : 'border-rose-500 bg-rose-50 ring-2 ring-rose-500/20 text-rose-900' }}'
                                                                    : 'border-gray-200 bg-white hover:bg-gray-50 text-gray-700'">
                                                            <div class="flex items-center justify-between w-full">
                                                                <span class="text-xs font-extrabold">{{ $movementType->getLabel() }}</span>
                                                            </div>
                                                            <span class="text-[10px] leading-tight text-gray-500">{{ $movementType->getDescription() }}</span>
                                                        </button>
                                                    @endforeach
                                                </div>
                                                <p x-show="modalData.hasError('type')" x-text="modalData.getError('type')" class="text-xs font-semibold text-danger-600 mt-1"></p>
                                                <div x-show="modalData.movementType === 'cash_refund'" class="mt-2 p-2.5 rounded-xl bg-amber-50 border border-amber-200 text-amber-900 text-xs font-semibold flex items-start gap-2" x-cloak>
                                                    <i class="ph ph-info text-base shrink-0 text-amber-700 mt-0.5"></i>
                                                    <span>{{ __('cash_shift.cash_refund_manual_helper') }}</span>
                                                </div>
                                            </div>

                                            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                                                <div>
                                                    <label for="posMovementAmountInput" class="block text-xs font-bold text-gray-700 mb-1.5">
                                                        {{ __('cash_shift.amount') }} <span class="text-danger-600">*</span>
                                                    </label>
                                                    <div class="relative flex items-center">
                                                        <span class="absolute start-3 text-gray-500 text-xs font-bold" x-text="currencySymbol"></span>
                                                        <input id="posMovementAmountInput"
                                                               type="number"
                                                               step="0.01"
                                                               min="0.01"
                                                               x-model="modalData.movementAmount"
                                                               @input="modalData.clearFieldError('amount')"
                                                               placeholder="0.00"
                                                               class="w-full bg-white text-gray-900 border border-gray-300 rounded-xl ps-11 pe-3 py-2.5 text-sm font-bold outline-none focus:border-primary-500 focus:ring-2 focus:ring-primary-500/20"
                                                               :class="modalData.hasError('amount') ? 'border-danger-500' : ''">
                                                    </div>
                                                    <p x-show="modalData.hasError('amount')" x-text="modalData.getError('amount')" class="text-xs font-semibold text-danger-600 mt-1"></p>
                                                </div>

                                                <div class="sm:col-span-2">
                                                    <label for="posMovementReasonInput" class="block text-xs font-bold text-gray-700 mb-1.5">
                                                        {{ __('cash_shift.reason') }} <span class="text-danger-600">*</span>
                                                    </label>
                                                    <input id="posMovementReasonInput"
                                                           required
                                                           type="text"
                                                           x-model="modalData.movementReason"
                                                           @input="modalData.clearFieldError('reason')"
                                                           placeholder="{{ __('cash_shift.reason_placeholder') }}"
                                                           class="w-full bg-white text-gray-900 border border-gray-300 rounded-xl px-3.5 py-2.5 text-sm outline-none focus:border-primary-500 focus:ring-2 focus:ring-primary-500/20"
                                                           :class="modalData.hasError('reason') ? 'border-danger-500' : ''">
                                                    <p x-show="modalData.hasError('reason')" x-text="modalData.getError('reason')" class="text-xs font-semibold text-danger-600 mt-1"></p>
                                                </div>
                                            </div>

                                            <div class="flex justify-end">
                                                <button type="submit" :disabled="isSavingShift" class="px-5 py-2.5 rounded-xl bg-primary-600 hover:bg-primary-700 text-white font-bold text-sm shadow-sm transition-colors disabled:opacity-50 flex items-center gap-2">
                                                    <i x-show="isSavingShift" class="ph ph-spinner animate-spin text-base"></i>
                                                    <i x-show="!isSavingShift" class="ph ph-plus-circle text-base"></i>
                                                    <span>{{ __('cash_shift.record_movement') }}</span>
                                                </button>
                                            </div>
                                        </form>

                                        <!-- Immutable Movement History List -->
                                        <div class="border-t border-gray-200 pt-4">
                                            <div class="flex items-center justify-between mb-2.5">
                                                <h4 class="text-xs font-extrabold text-gray-700 uppercase tracking-wide">{{ __('cash_shift.recent_movements') }}</h4>
                                                <span class="text-xs font-bold text-gray-500" x-text="activeShiftMovements.length"></span>
                                            </div>

                                            <div x-show="activeShiftMovements.length === 0" class="py-6 text-center text-xs font-medium text-gray-500 bg-gray-50 rounded-xl border border-dashed border-gray-200">
                                                {{ __('cash_shift.no_movements_yet') }}
                                            </div>

                                            <div x-show="activeShiftMovements.length > 0" class="space-y-2 max-h-52 overflow-y-auto pe-1">
                                                <template x-for="mv in activeShiftMovements" :key="mv.id">
                                                    <div class="p-3 rounded-xl bg-gray-50 border border-gray-200 flex items-center justify-between gap-3">
                                                        <div class="min-w-0">
                                                            <div class="flex items-center gap-2">
                                                                <span class="inline-flex items-center px-2 py-0.5 rounded-md text-[10px] font-bold"
                                                                      :class="mv.is_inflow ? 'bg-emerald-100 text-emerald-800' : 'bg-rose-100 text-rose-800'"
                                                                      x-text="mv.type_label"></span>
                                                                <span class="text-[11px] font-semibold text-gray-500" dir="ltr" x-text="mv.created_at_formatted"></span>
                                                            </div>
                                                            <p class="text-xs font-bold text-gray-800 mt-1 truncate" x-text="mv.reason"></p>
                                                        </div>
                                                        <div class="shrink-0 text-end">
                                                            <span class="text-sm font-extrabold"
                                                                  :class="mv.is_inflow ? 'text-emerald-700' : 'text-rose-700'"
                                                                  x-text="(mv.is_inflow ? '+ ' : '- ') + currencySymbol + ' ' + Number(mv.amount).toFixed(2)"></span>
                                                        </div>
                                                    </div>
                                                </template>
                                            </div>
                                        </div>
                                    </div>

                                    <!-- Tab 2: Blind Close Shift -->
                                    <div x-show="shiftDrawerTab === 'close'" class="p-5 overflow-y-auto space-y-4">
                                        <div x-show="cart.length > 0" class="p-3 bg-amber-50 border border-amber-200 text-amber-900 rounded-xl text-xs font-semibold flex items-start gap-2.5">
                                            <i class="ph ph-shopping-cart text-base shrink-0 text-amber-700 mt-0.5"></i>
                                            <span>{{ __('cash_shift.active_cart_warning') }}</span>
                                        </div>

                                        <div class="p-3.5 bg-primary-50 border border-primary-200 text-primary-900 rounded-xl text-xs font-medium flex items-start gap-2.5 leading-relaxed">
                                            <i class="ph ph-eye-slash text-base shrink-0 text-primary-700 mt-0.5"></i>
                                            <span>{{ __('cash_shift.blind_count_notice') }}</span>
                                        </div>

                                        <form @submit.prevent="submitCloseShift()" class="space-y-4">
                                            <div x-show="modalData.error" class="p-3 bg-danger-50 text-danger-700 text-xs font-bold rounded-xl border border-danger-200 flex items-start gap-2">
                                                <i class="ph ph-warning-circle text-base shrink-0"></i>
                                                <span x-text="modalData.error"></span>
                                            </div>

                                            <div>
                                                <label for="posActualCashInput" class="block text-xs font-bold text-gray-700 mb-1.5">
                                                    {{ __('cash_shift.actual_cash') }} <span class="text-danger-600">*</span>
                                                </label>
                                                <div class="relative flex items-center">
                                                    <span class="absolute start-3 text-gray-500 text-sm font-bold" x-text="currencySymbol"></span>
                                                    <input id="posActualCashInput"
                                                           type="number"
                                                           step="0.01"
                                                           min="0"
                                                           x-model="modalData.actualCash"
                                                           @input="modalData.clearFieldError('actual_cash')"
                                                           placeholder="0.00"
                                                           class="w-full bg-white text-gray-900 border border-gray-300 rounded-xl ps-12 pe-4 py-3 text-base font-extrabold outline-none focus:border-rose-500 focus:ring-2 focus:ring-rose-500/20"
                                                           :class="modalData.hasError('actual_cash') ? 'border-danger-500' : ''">
                                                </div>
                                                <p x-show="modalData.hasError('actual_cash')" x-text="modalData.getError('actual_cash')" class="text-xs font-semibold text-danger-600 mt-1"></p>
                                            </div>

                                            <div>
                                                <label for="posCloseNotesInput" class="block text-xs font-bold text-gray-700 mb-1.5">
                                                    {{ __('cash_shift.notes') }}
                                                </label>
                                                <textarea id="posCloseNotesInput"
                                                          rows="2"
                                                          x-model="modalData.closeNotes"
                                                          @input="modalData.clearFieldError('notes')"
                                                          placeholder="{{ __('cash_shift.notes_placeholder') }}"
                                                          class="w-full bg-white text-gray-900 border border-gray-300 rounded-xl px-3.5 py-2 text-sm outline-none focus:border-primary-500 focus:ring-2 focus:ring-primary-500/20"
                                                          :class="modalData.hasError('notes') ? 'border-danger-500' : ''"></textarea>
                                                <p x-show="modalData.hasError('notes')" x-text="modalData.getError('notes')" class="text-xs font-semibold text-danger-600 mt-1"></p>
                                            </div>

                                            <div class="pt-2 flex items-center gap-2.5">
                                                <button type="button" @click="closeShiftDrawerModal()" class="flex-1 py-2.5 rounded-xl border border-gray-200 bg-white hover:bg-gray-50 text-gray-700 font-bold text-sm transition-colors">
                                                    {{ __('pos.cancel') }}
                                                </button>
                                                <button type="submit" :disabled="isSavingShift" class="flex-1 py-2.5 rounded-xl bg-rose-600 hover:bg-rose-700 text-white font-bold text-sm shadow-sm transition-colors disabled:opacity-50 flex items-center justify-center gap-2">
                                                    <i x-show="isSavingShift" class="ph ph-spinner animate-spin text-base"></i>
                                                    <i x-show="!isSavingShift" class="ph ph-lock-key text-base"></i>
                                                    <span>{{ __('cash_shift.close_shift') }}</span>
                                                </button>
                                            </div>
                                        </form>
                                    </div>
                                </div>
                            </template>
                        </div>
                    </template>
                </div>

                <!-- Sale Return Lookup Modal -->
                <div x-show="activeModal === 'saleReturn'" class="fixed inset-0 bg-gray-900/60 backdrop-blur-sm z-[100] flex items-center justify-center p-4" x-cloak>
                    <template x-if="activeModal === 'saleReturn'">
                        <div class="bg-white rounded-2xl shadow-2xl border border-gray-200 w-full max-w-xl overflow-hidden flex flex-col max-h-[90vh]" @click.outside="closeModal()">
                    <!-- Header -->
                    <div class="px-5 py-4 bg-linear-to-r from-rose-50 to-white border-b border-gray-200 flex items-center justify-between gap-3 shrink-0">
                        <div class="flex items-center gap-3 min-w-0">
                            <div class="w-10 h-10 rounded-xl bg-rose-100 text-rose-600 flex items-center justify-center shrink-0">
                                <i class="ph ph-arrow-u-up-left text-xl font-bold"></i>
                            </div>
                            <div class="min-w-0">
                                <h3 class="text-base font-extrabold text-gray-900 truncate">{{ __('pos.return_modal_title') }}</h3>
                                <p class="text-xs text-gray-500 font-medium leading-snug">{{ __('pos.return_modal_subtitle') }}</p>
                            </div>
                        </div>
                        <button type="button" @click="closeModal()" class="w-8 h-8 rounded-lg flex items-center justify-center text-gray-400 hover:text-gray-700 hover:bg-gray-100 transition-colors shrink-0">
                            <i class="ph ph-x text-lg font-bold"></i>
                        </button>
                    </div>

                    <!-- Body -->
                    <div class="p-5 space-y-4 overflow-y-auto">
                        <!-- Subtle Open-Shift Reminder -->
                        <div x-show="backOfficeRequireOpenShift && !activeShift" x-cloak class="p-3 bg-amber-50 border border-amber-200 rounded-xl flex items-start justify-between gap-3 text-xs text-amber-900">
                            <div class="flex items-start gap-2">
                                <i class="ph ph-warning text-base text-amber-600 shrink-0 mt-0.5"></i>
                                <span class="font-semibold leading-relaxed">{{ __('pos.return_shift_required_notice') }}</span>
                            </div>
                            @if ($this->canManageOwnShift)
                                <button type="button"
                                        @click.stop="openOpenShiftModal()"
                                        class="shrink-0 px-2.5 py-1 rounded-lg bg-amber-600 hover:bg-amber-700 text-white font-bold text-[11px] transition-colors">
                                    {{ __('pos.return_open_shift_first') }}
                                </button>
                            @endif
                        </div>

                        <!-- Top Banner Error (unmapped/business errors) -->
                        <div x-show="modalData.error" x-cloak class="p-3 bg-danger-50 text-danger-700 text-xs font-bold rounded-xl border border-danger-200 flex items-start gap-2">
                            <i class="ph ph-warning-circle text-base shrink-0 mt-0.5"></i>
                            <span x-text="modalData.error"></span>
                        </div>

                        <!-- Invoice Number Lookup Form -->
                        <form @submit.prevent="lookupReturnInvoice()" class="space-y-1.5">
                            <label for="posReturnInvoiceInput" class="block text-xs font-bold text-gray-700">
                                {{ __('pos.return_invoice_number_label') }}
                            </label>
                            <div class="flex items-center gap-2">
                                <div class="relative flex-1">
                                    <i class="ph ph-magnifying-glass absolute start-3 top-1/2 -translate-y-1/2 text-gray-400 text-base"></i>
                                    <input id="posReturnInvoiceInput"
                                           type="text"
                                           dir="ltr"
                                           x-model="modalData.returnInvoiceNumber"
                                           @input="modalData.clearFieldError('invoice_number'); returnLookupResult = null;"
                                           placeholder="{{ __('pos.return_invoice_number_placeholder') }}"
                                           class="w-full bg-white text-gray-900 border border-gray-300 rounded-xl ps-9 pe-3 py-2.5 text-sm font-mono font-bold outline-none focus:border-rose-500 focus:ring-2 focus:ring-rose-500/20"
                                           :class="modalData.hasError('invoice_number') ? 'border-danger-500' : ''">
                                </div>
                                <button type="submit"
                                        :disabled="isSearchingReturn"
                                        class="px-4 py-2.5 rounded-xl bg-rose-600 hover:bg-rose-700 text-white text-sm font-bold transition-colors shadow-sm disabled:opacity-50 flex items-center gap-2 shrink-0">
                                    <i x-show="isSearchingReturn" class="ph ph-spinner animate-spin text-base"></i>
                                    <i x-show="!isSearchingReturn" class="ph ph-magnifying-glass text-base"></i>
                                    <span>{{ __('pos.return_find_btn') }}</span>
                                </button>
                            </div>
                            <p x-show="modalData.hasError('invoice_number')" x-text="modalData.getError('invoice_number')" class="text-xs font-semibold text-danger-600"></p>
                        </form>

                        <!-- Invoice Preview Card (Option A1 — real target="_blank" link, never popup-blocked) -->
                        <div x-show="returnLookupResult" x-cloak class="p-4 rounded-xl border-2 border-emerald-200 bg-emerald-50/50 space-y-3">
                            <template x-if="returnLookupResult">
                                <div class="space-y-3">
                                    <div class="flex items-start justify-between gap-3">
                                        <div class="min-w-0">
                                            <div class="flex flex-wrap items-center gap-2">
                                                <span class="font-mono font-extrabold text-sm text-gray-900" dir="ltr" x-text="returnLookupResult.invoice_number"></span>
                                                <span x-show="returnLookupResult.is_partially_returned"
                                                      class="inline-flex items-center px-2 py-0.5 rounded-md bg-amber-100 text-amber-800 text-[10px] font-bold"
                                                      x-text="returnLookupResult.return_status_label"></span>
                                                <span x-show="returnLookupResult.is_different_store"
                                                      class="inline-flex items-center px-2 py-0.5 rounded-md bg-amber-100 text-amber-900 border border-amber-200 text-[10px] font-bold"
                                                      x-text="@js(__('pos.return_other_store_badge', ['store' => '__STORE__'])).replace('__STORE__', returnLookupResult.store_name)"></span>
                                            </div>
                                            <p class="text-xs text-gray-600 font-medium mt-1">
                                                <span x-text="returnLookupResult.customer_name"></span>
                                                <span class="mx-1 text-gray-300">&middot;</span>
                                                <span dir="ltr" x-text="returnLookupResult.finalized_at_formatted"></span>
                                            </p>
                                        </div>
                                        <div class="text-end shrink-0">
                                            <div class="text-sm font-extrabold text-emerald-700" dir="ltr" x-text="currencySymbol + ' ' + Number(returnLookupResult.total_amount).toFixed(2)"></div>
                                            <div class="text-[11px] font-semibold text-gray-500" x-text="returnLookupResult.payment_method_label"></div>
                                        </div>
                                    </div>

                                    <a :href="returnLookupResult.return_url"
                                       target="_blank"
                                       rel="noopener"
                                       @click="closeModal()"
                                       class="w-full py-2.5 px-4 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-extrabold flex items-center justify-center gap-2 shadow-sm transition-colors">
                                        <i class="ph ph-arrow-u-up-left text-base"></i>
                                        <span>{{ __('pos.return_start_btn') }}</span>
                                        <i class="ph ph-arrow-square-out text-base opacity-80"></i>
                                    </a>
                                </div>
                            </template>
                        </div>

                        <!-- Recent Returnable Sales Quick-Pick -->
                        <div class="border-t border-gray-200 pt-4 space-y-2.5">
                            <div class="flex items-center justify-between">
                                <h4 class="text-xs font-extrabold text-gray-700 uppercase tracking-wide flex items-center gap-1.5">
                                    <i class="ph ph-clock-counter-clockwise text-sm text-gray-500"></i>
                                    <span>{{ __('pos.recent_returnable_sales') }}</span>
                                </h4>
                                <span x-show="!isLoadingRecentReturns" class="text-[11px] font-bold text-gray-400" x-text="recentReturnableInvoices.length"></span>
                            </div>

                            <div x-show="isLoadingRecentReturns" class="py-6 flex items-center justify-center text-gray-400 gap-2 text-xs font-semibold">
                                <i class="ph ph-spinner animate-spin text-base"></i>
                                <span>{{ __('pos.loading') }}</span>
                            </div>

                            <div x-show="!isLoadingRecentReturns && recentReturnableInvoices.length === 0" x-cloak class="py-5 text-center text-xs font-medium text-gray-500 bg-gray-50 rounded-xl border border-dashed border-gray-200">
                                {{ __('pos.no_recent_returnable_sales') }}
                            </div>

                            <div x-show="!isLoadingRecentReturns && recentReturnableInvoices.length > 0" x-cloak class="space-y-2 max-h-56 overflow-y-auto pe-1">
                                <template x-for="inv in recentReturnableInvoices" :key="inv.id">
                                    <div class="p-3 rounded-xl bg-gray-50 hover:bg-gray-100/80 border border-gray-200 flex items-center justify-between gap-3 transition-colors">
                                        <div class="min-w-0">
                                            <div class="flex flex-wrap items-center gap-1.5">
                                                <span class="font-mono text-xs font-extrabold text-gray-900" dir="ltr" x-text="inv.invoice_number"></span>
                                                <span x-show="inv.is_partially_returned"
                                                      class="px-1.5 py-0.5 rounded bg-amber-100 text-amber-800 text-[10px] font-bold"
                                                      x-text="inv.return_status_label"></span>
                                            </div>
                                            <p class="text-[11px] font-medium text-gray-500 mt-0.5 truncate">
                                                <span x-text="inv.customer_name"></span>
                                                <span class="mx-1 text-gray-300">&middot;</span>
                                                <span x-text="inv.payment_method_label"></span>
                                                <span class="mx-1 text-gray-300">&middot;</span>
                                                <span dir="ltr" x-text="inv.finalized_at_formatted"></span>
                                            </p>
                                        </div>
                                        <div class="flex items-center gap-2.5 shrink-0">
                                            <span class="text-xs font-extrabold text-gray-800" dir="ltr" x-text="currencySymbol + ' ' + Number(inv.total_amount).toFixed(2)"></span>
                                            <a :href="inv.return_url"
                                               target="_blank"
                                               rel="noopener"
                                               @click="closeModal()"
                                               class="px-2.5 py-1.5 rounded-lg bg-white hover:bg-rose-50 border border-gray-300 hover:border-rose-300 text-rose-700 text-xs font-bold flex items-center gap-1 transition-colors">
                                                <span>{{ __('pos.return_quick_btn') }}</span>
                                                <i class="ph ph-arrow-square-out text-xs"></i>
                                            </a>
                                        </div>
                                    </div>
                                </template>
                            </div>
                        </div>
                    </div>

                    <!-- Footer -->
                    <div class="px-5 py-3 bg-gray-50 border-t border-gray-200 flex items-center justify-between gap-3 shrink-0">
                        <a href="{{ \App\Filament\Resources\SaleReturnInvoices\SaleReturnInvoiceResource::getUrl('create') }}"
                           target="_blank"
                           rel="noopener"
                           @click="closeModal()"
                           class="text-xs font-bold text-primary-600 hover:text-primary-700 flex items-center gap-1.5 transition-colors">
                            <span>{{ __('pos.return_open_blank_link') }}</span>
                            <i class="ph ph-arrow-square-out text-sm"></i>
                        </a>
                        <button type="button" @click="closeModal()" class="px-4 py-1.5 rounded-xl border border-gray-300 bg-white hover:bg-gray-100 text-gray-700 text-xs font-bold transition-colors">
                            {{ __('pos.cancel') }}
                        </button>
                    </div>
                        </div>
                    </template>
                </div>
            </div>
        </template>
        </div>
    </div>

    <!-- Alpine.js POS State Engine -->
    <script>
        /**
         * Standardized client handler for Livewire RpcResponse envelopes.
         */
        window.RpcHandler = window.RpcHandler || {
            /**
             * Applies an RpcResponse envelope to the given Alpine modal state.
             *
             * @param {Object} response - The RpcResponse from Livewire
             * @param {Object} targetState - The modalData object
             * @param {Array<string>|null} knownFields - List of input field names present in the active form.
             *                                            If provided, errors matching these fields will ONLY
             *                                            appear under their inputs, not in the top banner.
             *                                            Unmapped errors (like store_id) will appear in targetState.error.
             * @returns {boolean} True if operation succeeded, false otherwise
             */
            handle(response, targetState, knownFields = null) {
                if (!response || typeof response !== 'object') {
                    targetState.error = '{{ __('pos.unexpected_error') }}';
                    targetState.errors = {};
                    return false;
                }

                if (response.success) {
                    targetState.error = '';
                    targetState.errors = {};
                    return true;
                }

                targetState.errors = response.errors || {};

                if (Array.isArray(knownFields) && knownFields.length > 0) {
                    const unmappedField = Object.keys(targetState.errors).find(f => !knownFields.includes(f));

                    if (unmappedField && Array.isArray(targetState.errors[unmappedField]) && targetState.errors[unmappedField].length > 0) {
                        targetState.error = targetState.errors[unmappedField][0];
                    } else if (Object.keys(targetState.errors).length === 0) {
                        targetState.error = response.message || '{{ __('pos.operation_failed') }}';
                    } else {
                        targetState.error = '';
                    }
                } else {
                    targetState.error = response.message
                        || this.getFirstError(response.errors)
                        || '{{ __('pos.operation_failed') }}';
                }

                return false;
            },

            /**
             * Extracts the first error message from the dictionary.
             */
            getFirstError(errors) {
                if (!errors || typeof errors !== 'object') return null;
                for (const field of Object.keys(errors)) {
                    if (Array.isArray(errors[field]) && errors[field].length > 0) {
                        return errors[field][0];
                    }
                }
                return null;
            }
        };

        /**
         * Helper to construct a fresh modalData state object with reactive error helpers.
         */
        window.createDefaultModalData = window.createDefaultModalData || function () {
            return {
                name: '',
                index: null,
                type: 'fixed',
                amount: 0,
                unitPrice: 0,
                isNegotiable: false,
                minAllowed: 0,
                minAllowedTotal: 0,
                subtotal: 0,
                error: '',
                errors: {},
                destinationId: '',
                cost: 0,
                address: '',
                customer: { name: '', phone: '', email: '', address: '' },
                newItem: { presetId: '', name: '', amount: 0, action_type: 'addition', notes: '' },
                items: [],
                openingFloat: '',
                notes: '',
                movementType: 'cash_in',
                movementAmount: '',
                movementReason: '',
                actualCash: '',
                closeNotes: '',
                returnInvoiceNumber: '',

                hasError(field) {
                    return Boolean(this.errors && this.errors[field] && this.errors[field].length > 0);
                },
                getError(field) {
                    return this.hasError(field) ? this.errors[field][0] : '';
                },
                getAllErrors(field) {
                    return this.hasError(field) ? this.errors[field] : [];
                },
                clearFieldError(field) {
                    if (this.errors && this.errors[field]) {
                        const { [field]: _, ...rest } = this.errors;
                        this.errors = rest;
                        if (Object.keys(this.errors).length === 0) {
                            this.error = '';
                        }
                    }
                },
                clearErrors() {
                    this.error = '';
                    this.errors = {};
                }
            };
        }

        /**
         * Morph-safe helper utilities for POS barcode scanning and normalization.
         */
        window.PosBarcodeScanner = window.PosBarcodeScanner || {
            arabicDigitMap: {
                '٠': '0', '١': '1', '٢': '2', '٣': '3', '٤': '4',
                '٥': '5', '٦': '6', '٧': '7', '٨': '8', '٩': '9',
                '۰': '0', '۱': '1', '۲': '2', '۳': '3', '۴': '4',
                '۵': '5', '۶': '6', '۷': '7', '۸': '8', '۹': '9',
            },

            normalize(raw) {
                if (typeof raw !== 'string') return '';
                const withoutControls = raw.replace(/[\x00-\x1F\x7F]+/g, '');
                const asciiDigits = withoutControls.replace(/[٠-٩۰-۹]/g, (ch) => this.arabicDigitMap[ch] ?? ch);
                return asciiDigits.trim();
            },

            isEditableTarget(el) {
                if (!el || typeof el !== 'object') return false;
                const tag = (el.tagName || '').toUpperCase();
                return tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || Boolean(el.isContentEditable);
            }
        };

        window.registerPosSystemComponent = function () {
            if (window.__posSystemRegistered || typeof window.Alpine === 'undefined') {
                return;
            }
            window.__posSystemRegistered = true;

            window.Alpine.data('posSystem', () => ({
                // Server-owned reference data — read directly from $wire (auto-synced by Livewire)
                get storeId() {
                    return this.$wire.storeId;
                },
                get storeName() {
                    return this.$wire.storeName;
                },
                get currencySymbol() {
                    return this.$wire.currencySymbol || '$';
                },
                get stores() {
                    return this.$wire.storeList || [];
                },
                get canSwitchStore() {
                    return this.stores.some(s => s.id !== this.storeId);
                },
                get categories() {
                    return this.$wire.categoryList || [];
                },
                get customers() {
                    return this.$wire.customerList || [];
                },
                get shippingDestinations() {
                    return this.$wire.shippingDestinationList || [];
                },
                get paymentMethods() {
                    return this.$wire.paymentMethodList || [];
                },
                get requireOpenShift() {
                    return Boolean(this.$wire.requireOpenShift);
                },
                get backOfficeRequireOpenShift() {
                    return Boolean(this.$wire.backOfficeRequireOpenShift);
                },
                get activeShift() {
                    return this.$wire.activeShift || null;
                },
                get activeShiftMovements() {
                    return this.$wire.activeShiftMovements || [];
                },
                get isCheckoutBlockedByShift() {
                    return Boolean(this.requireOpenShift && !this.activeShift);
                },

                extraItemPresets: [], // Loaded on demand

                globalDiscountAmount: 0,
                globalDiscountType: 'fixed',

                shippingCost: 0,
                shippingDestinationId: null,
                shippingDestinationIsActive: true,
                shippingAddress: '',

                extraItems: [],

                cart: [],

                // Payment Method (Explicitly chosen in UI, defaults to cash)
                paymentMethod: 'cash',

                // Customer selection
                selectedCustomerId: null,
                selectedCustomerName: '{{ __('pos.walk_in') }}',
                selectedCustomerIsActive: true,

                // Category selection
                selectedCategoryId: null,

                // Local processing & Modal state
                shortcuts: @js($shortcuts),
                enabledPaymentMethods: @js(array_column(\App\Enums\PaymentMethod::cases(), 'value')),
                barcodeQuery: '',
                searchQuery: @js($this->search),
                scanQueue: [],
                isScanning: false,
                scanFeedback: null,
                scanFeedbackDurations: { success: 5000, warning: 8000, error: 10000 },
                lastScannedVariantId: null,
                _searchDebounceTimer: null,
                _scanFeedbackTimer: null,
                _scanFeedbackRemainingMs: 0,
                _scanFeedbackStartedAt: 0,
                _scanHighlightTimer: null,
                _wedgeBuffer: '',
                _wedgeLastKeyTs: 0,
                _wedgeResetTimer: null,
                isProcessing: false,
                isSavingCustomer: false,
                isSavingDestination: false,
                isSavingShift: false,
                isSearchingReturn: false,
                isLoadingRecentReturns: false,
                returnLookupResult: null,
                recentReturnableInvoices: [],
                shiftDrawerTab: 'movements',
                shiftCloseResult: null,
                isSoundMuted: false,
                showSuccessModal: false,
                completedInvoiceNumber: '',
                completedInvoiceTotal: 0,

                // New modals state
                activeModal: null, // 'itemDiscount', 'extraItems', 'globalDiscount', 'shipping', 'confirmClearCart', 'newCustomer', 'checkout', 'holdCart', 'heldCarts', 'cartConflict', 'confirmDiscard'
                showNewDestinationForm: false,
                newDestination: { name: '', cost: 0 },
                modalData: window.createDefaultModalData(),

                // Held Carts & Resumed Draft state
                get heldCartsCount() {
                    return this.$wire.heldCartsCount || 0;
                },
                heldInvoicesList: [],
                heldInvoicesSearch: '',
                isLoadingHeldInvoices: false,
                holdReferenceInput: '',
                pendingResumeDraftId: null,
                discardTargetInvoice: null,
                shouldPrintHeldSlip: false,

                // Tracking resumed draft invoice currently loaded in cart
                resumedInvoiceId: null,
                resumedInvoiceNumber: '',
                resumedHoldReference: '',

                get filteredHeldInvoices() {
                    return this.heldInvoicesList;
                },

                get searchResultsHint() {
                    const template = @js(__('pos.search_results_count_hint', ['count' => ':count', 'query' => ':query']));
                    return template
                        .replace(':count', this.heldInvoicesList.length)
                        .replace(':query', this.heldInvoicesSearch);
                },

                // Checkout Settlement State
                checkoutModalData: {
                    paymentMethod: 'cash',
                    amountTendered: 0,
                    printReceipt: true,
                },

                init() {
                    this.restoreLangSwitchState();
                    this.isSoundMuted = window.PosSoundEngine ? window.PosSoundEngine.isMuted() : false;

                    this._soundStateHandler = (e) => {
                        this.isSoundMuted = Boolean(e.detail?.muted);
                    };
                    window.addEventListener('pos-sound-state-changed', this._soundStateHandler);

                    const altHeldKey = (this.shortcuts.held_carts_alt || 'Alt+H').split('+').pop().toLowerCase();

                    this._keydownHandler = (e) => {
                        // Handle Escape to close active modal
                        if (e.key === 'Escape') {
                            if (this.showSuccessModal) {
                                this.closeSuccessModal();
                                return;
                            }
                            if (this.activeModal) {
                                this.closeModal();
                                return;
                            }
                        }
                        if (e.key === 'Enter') {
                            if (this.showSuccessModal) {
                                this.closeSuccessModal();
                                return;
                            }
                            if (this.activeModal === 'checkout' && !this.isCheckoutBlocked) {
                                e.preventDefault();
                                this.submitCheckout();
                                return;
                            }
                            if (this.activeModal === 'holdCart') {
                                e.preventDefault();
                                this.confirmHoldCart(false);
                                return;
                            }
                        }
                        // Don't intercept shortcuts if a modal is open
                        if (this.activeModal || this.showSuccessModal) return;

                        if (e.key === this.shortcuts.barcode) {
                            e.preventDefault();
                            this.resetWedgeBuffer();
                            this.focusBarcode();
                            return;
                        }
                        if (e.key === this.shortcuts.search) {
                            e.preventDefault();
                            this.resetWedgeBuffer();
                            this.focusSearch();
                            return;
                        }
                        if (e.key === this.shortcuts.clear_cart) {
                            e.preventDefault();
                            this.resetWedgeBuffer();
                            this.confirmClearCart();
                            return;
                        }
                        if (e.key === this.shortcuts.held_carts || (e.altKey && e.key.toLowerCase() === altHeldKey)) {
                            e.preventDefault();
                            this.resetWedgeBuffer();
                            this.openHeldInvoicesModal();
                            return;
                        }
                        if (e.key === this.shortcuts.hold_cart) {
                            e.preventDefault();
                            this.resetWedgeBuffer();
                            @if ($this->canHoldCart)
                                this.openHoldModal();
                            @endif
                            return;
                        }
                        if (e.key === this.shortcuts.sale_return) {
                            e.preventDefault();
                            this.resetWedgeBuffer();
                            @if ($this->canCreateSaleReturn)
                                this.openSaleReturnModal();
                            @endif
                            return;
                        }

                        // Global background hardware barcode scanner wedge (Option A: Enter-only terminator)
                        if (
                            !this.storeId
                            || window.PosBarcodeScanner.isEditableTarget(document.activeElement)
                            || e.ctrlKey
                            || e.altKey
                            || e.metaKey
                        ) {
                            this.resetWedgeBuffer();
                            return;
                        }

                        if (e.key === 'Enter') {
                            if (e.isComposing || e.keyCode === 229) {
                                return;
                            }
                            if (this._wedgeBuffer.length >= 3) {
                                e.preventDefault();
                                const scanned = this._wedgeBuffer;
                                this.resetWedgeBuffer();
                                this.enqueueBarcodeScan(scanned, { source: 'global_wedge', isBurst: true });
                            } else {
                                this.resetWedgeBuffer();
                            }
                            return;
                        }

                        if (e.key.length === 1) {
                            if (e.key === ' ' && this._wedgeBuffer.length > 0) {
                                e.preventDefault();
                            }
                            const delta = this._wedgeLastKeyTs ? (e.timeStamp - this._wedgeLastKeyTs) : 0;
                            if (this._wedgeBuffer.length > 0 && delta > 80) {
                                this._wedgeBuffer = '';
                            }
                            this._wedgeBuffer += e.key;
                            this._wedgeLastKeyTs = e.timeStamp;

                            if (this._wedgeResetTimer) {
                                clearTimeout(this._wedgeResetTimer);
                            }
                            this._wedgeResetTimer = setTimeout(() => this.resetWedgeBuffer(), 150);
                        }
                    };
                    window.addEventListener('keydown', this._keydownHandler);

                    // Listen to Livewire checkout events
                    this._checkoutSuccessHandler = (e) => {
                        this.handleCheckoutSuccess(e.detail[0] || e.detail);
                    };
                    window.addEventListener('checkout-successful', this._checkoutSuccessHandler);

                    this._cartHeldHandler = (e) => {
                        this.handleCartHeld(e.detail ? (e.detail[0] || e.detail) : null);
                    };
                    window.addEventListener('cart-held-successful', this._cartHeldHandler);
                },

                destroy() {
                    this.resetScannerState(false);
                    if (this._soundStateHandler) {
                        window.removeEventListener('pos-sound-state-changed', this._soundStateHandler);
                        this._soundStateHandler = null;
                    }
                    if (this._keydownHandler) {
                        window.removeEventListener('keydown', this._keydownHandler);
                        this._keydownHandler = null;
                    }
                    if (this._checkoutSuccessHandler) {
                        window.removeEventListener('checkout-successful', this._checkoutSuccessHandler);
                        this._checkoutSuccessHandler = null;
                    }
                    if (this._cartHeldHandler) {
                        window.removeEventListener('cart-held-successful', this._cartHeldHandler);
                        this._cartHeldHandler = null;
                    }
                },

                get selectedCategoryName() {
                    if (!this.selectedCategoryId) return '{{ __('pos.all_categories') }}';
                    const cat = this.$wire.categoryList.find(c => c.id == this.selectedCategoryId);
                    return cat ? cat.name : '{{ __('pos.all_categories') }}';
                },

                get selectedCustomerInitials() {
                    if (!this.selectedCustomerName) return 'W';
                    return this.selectedCustomerName.charAt(0).toUpperCase();
                },

                parseNonNegativeNumber(rawValue) {
                    if (rawValue === null || rawValue === undefined) {
                        return { valid: false, isEmpty: true, isNegative: false, value: null };
                    }
                    const normalized = String(rawValue).trim();
                    if (normalized === '') {
                        return { valid: false, isEmpty: true, isNegative: false, value: null };
                    }
                    if (!/^-?(?:\d+(?:\.\d+)?|\.\d+)$/.test(normalized)) {
                        return { valid: false, isEmpty: false, isNegative: false, value: null };
                    }
                    const parsed = Number(normalized);
                    if (!Number.isFinite(parsed)) {
                        return { valid: false, isEmpty: false, isNegative: false, value: null };
                    }
                    if (parsed < 0) {
                        return { valid: false, isEmpty: false, isNegative: true, value: null };
                    }
                    return { valid: true, isEmpty: false, isNegative: false, value: parsed };
                },

                buildFormattedCart() {
                    return this.cart.map(item => ({
                        variant_id: item.variant_id,
                        qty: item.qty,
                        discount_type: item.discountType,
                        discount_amount: item.discountAmount,
                        price_type: item.priceType
                    }));
                },

                buildCheckoutMetaData(holdReference = null) {
                    return {
                        customer_id: this.selectedCustomerId || null,
                        store_id: this.storeId || null,
                        payment_method: this.paymentMethod,
                        global_discount_type: this.globalDiscountType,
                        global_discount_amount: this.globalDiscountAmount,
                        shipping_destination_id: this.shippingDestinationId || null,
                        shipping_cost: this.shippingCost,
                        shipping_address: this.shippingAddress || null,
                        draft_invoice_id: this.resumedInvoiceId || null,
                        hold_reference: holdReference ?? (this.resumedHoldReference || null),
                        extra_items: this.extraItems,
                    };
                },

                roundMoney(amount) {
                    return Math.round(((parseFloat(amount) || 0) + Number.EPSILON) * 100) / 100;
                },

                floorPercentage(pct) {
                    return Math.floor((Math.max(0, pct) * 100) + 1e-9) / 100;
                },

                getItemUnitPrice(item) {
                    return item.priceType === 'wholesale' ? item.wholesale_price : item.retail_price;
                },

                getItemMinAllowedPrice(item) {
                    const isNegotiable = item.priceType === 'wholesale'
                        ? !!item.wholesale_is_price_negotiable
                        : !!item.retail_is_price_negotiable;

                    if (!isNegotiable) {
                        return this.getItemUnitPrice(item);
                    }

                    const minPrice = item.priceType === 'wholesale'
                        ? item.min_wholesale_price
                        : item.min_retail_price;

                    return parseFloat(minPrice) || 0;
                },

                get cartSubtotal() {
                    return this.cart.reduce((sum, item) => {
                        return sum + (this.getItemUnitPrice(item) * item.qty);
                    }, 0);
                },

                get cartItemsDiscountTotal() {
                    return this.cart.reduce((sum, item) => {
                        let activePrice = this.getItemUnitPrice(item);
                        let itemDiscount = item.discountType === 'percentage'
                            ? (activePrice * (item.discountAmount / 100))
                            : (parseFloat(item.discountAmount) || 0);
                        return sum + (itemDiscount * item.qty);
                    }, 0);
                },

                get cartSubtotalAfterItemsDiscount() {
                    return Math.max(0, this.cartSubtotal - this.cartItemsDiscountTotal);
                },

                get cartGlobalDiscount() {
                    let base = this.cartSubtotalAfterItemsDiscount;
                    let discount = this.globalDiscountType === 'percentage'
                        ? (base * ((parseFloat(this.globalDiscountAmount) || 0) / 100))
                        : (parseFloat(this.globalDiscountAmount) || 0);
                    return Math.min(discount, base);
                },

                get cartMinAllowedTotal() {
                    return this.roundMoney(
                        this.cart.reduce((sum, item) => sum + (this.getItemMinAllowedPrice(item) * item.qty), 0)
                    );
                },

                get cartMaxGlobalDiscount() {
                    return Math.max(0, this.roundMoney(this.cartSubtotalAfterItemsDiscount - this.cartMinAllowedTotal));
                },

                get isGlobalDiscountViolated() {
                    if (this.cart.length === 0 || this.cartGlobalDiscount <= 0) {
                        return false;
                    }

                    return this.roundMoney(this.cartSubtotalAfterItemsDiscount - this.cartGlobalDiscount) < this.cartMinAllowedTotal;
                },

                get globalDiscountViolationMessage() {
                    return @js(__('pos.global_discount_exceeds_minimum_banner', ['max' => '__MAX__']))
                        .replace('__MAX__', `${this.currencySymbol} ${this.cartMaxGlobalDiscount.toFixed(2)}`);
                },

                get globalModalCalculatedDiscount() {
                    const subtotal = this.modalData.subtotal || 0;
                    const parsed = this.parseNonNegativeNumber(this.modalData.amount);
                    const amount = parsed.valid ? parsed.value : 0;

                    return this.modalData.type === 'percentage'
                        ? (subtotal * (amount / 100))
                        : amount;
                },

                get globalModalFinalTotal() {
                    return Math.max(0, (this.modalData.subtotal || 0) - this.globalModalCalculatedDiscount);
                },

                get globalModalMaxPercentage() {
                    const subtotal = this.modalData.subtotal || 0;
                    if (subtotal <= 0) {
                        return 0;
                    }

                    const room = Math.max(0, subtotal - (this.modalData.minAllowedTotal || 0));

                    return this.floorPercentage((room / subtotal) * 100);
                },

                get itemModalCalculatedDiscount() {
                    const unitPrice = this.modalData.unitPrice || 0;
                    const parsed = this.parseNonNegativeNumber(this.modalData.amount);
                    const amount = parsed.valid ? parsed.value : 0;

                    return this.modalData.type === 'percentage'
                        ? (unitPrice * (amount / 100))
                        : amount;
                },

                get itemModalMaxPercentage() {
                    const unitPrice = this.modalData.unitPrice || 0;
                    if (unitPrice <= 0) {
                        return 0;
                    }

                    const room = Math.max(0, unitPrice - (this.modalData.minAllowed || 0));

                    return this.floorPercentage((room / unitPrice) * 100);
                },

                get cartTotalDiscounts() {
                    return this.cartItemsDiscountTotal + this.cartGlobalDiscount;
                },

                get extraItemsTotal() {
                    return this.extraItems.reduce((sum, item) => {
                        return item.action_type === 'addition' ? sum + item.amount : sum - item.amount;
                    }, 0);
                },

                get cartTotal() {
                    let baseAfterGlobal = this.cartSubtotalAfterItemsDiscount - this.cartGlobalDiscount;
                    let extras = this.extraItemsTotal;
                    let shipping = parseFloat(this.shippingCost) || 0;

                    return Math.max(0, baseAfterGlobal + extras + shipping);
                },

                get cartItemCount() {
                    const total = this.cart.reduce((sum, item) => sum + (parseFloat(item.qty) || 0), 0);
                    return Math.round(total * 1000) / 1000;
                },

                get hasInvalidCartItems() {
                    if (this.isGlobalDiscountViolated) {
                        return true;
                    }

                    if ((this.selectedCustomerId && !this.selectedCustomerIsActive) || (this.shippingDestinationId && !this.shippingDestinationIsActive)) {
                        return true;
                    }

                    return this.cart.some(item => {
                        const inactiveViolated = item.is_active === false;
                        const wholesaleViolated = item.priceType === 'wholesale' && item.wholesale_qty_threshold > 0 && item.qty < item.wholesale_qty_threshold;
                        const stockViolated = item.stock !== undefined && item.qty > item.stock;
                        return inactiveViolated || wholesaleViolated || stockViolated;
                    });
                },

                get changeDue() {
                    if (this.checkoutModalData.paymentMethod !== 'cash') return 0;
                    const tendered = parseFloat(this.checkoutModalData.amountTendered) || 0;
                    const diff = tendered - this.cartTotal;
                    return diff > 0 ? Math.round(diff * 100) / 100 : 0;
                },

                get shortageAmount() {
                    if (this.checkoutModalData.paymentMethod !== 'cash') return 0;
                    const tendered = Math.max(0, parseFloat(this.checkoutModalData.amountTendered) || 0);
                    const diff = this.cartTotal - tendered;
                    return diff > 0 ? Math.round(diff * 100) / 100 : 0;
                },

                get isCheckoutUnderpaid() {
                    if (this.checkoutModalData.paymentMethod !== 'cash') return false;
                    const tendered = parseFloat(this.checkoutModalData.amountTendered) || 0;
                    return Math.round(tendered * 100) < Math.round(this.cartTotal * 100);
                },

                get isCheckoutBlocked() {
                    return this.cart.length === 0 || this.isProcessing || this.hasInvalidCartItems || this.isCheckoutBlockedByShift || !this.enabledPaymentMethods.includes(this.checkoutModalData.paymentMethod) || this.isCheckoutUnderpaid;
                },

                // Customer selection & inline creation
                selectCustomer(c) {
                    this.selectedCustomerIsActive = true;
                    if (!c) {
                        this.selectedCustomerId = null;
                        this.selectedCustomerName = '{{ __('pos.walk_in') }}';
                    } else {
                        this.selectedCustomerId = c.id;
                        this.selectedCustomerName = c.name;
                    }
                },

                openCustomerModal() {
                    this.openModal('newCustomer', {
                        customer: { name: '', phone: '', email: '', address: '' },
                        error: '',
                        errors: {}
                    });
                },

                async saveNewCustomer() {
                    if (!this.modalData.customer?.name) return;
                    this.isSavingCustomer = true;
                    this.modalData.clearErrors();

                    try {
                        const response = await this.$wire.createCustomer(this.modalData.customer);

                        if (!window.RpcHandler.handle(response, this.modalData, ['name', 'phone', 'email', 'address'])) {
                            this.playSound('error');
                            return;
                        }

                        const created = response.data;
                        this.selectCustomer(created);
                        this.closeModal();
                        this.playSound('action_success');

                    } catch (e) {
                        console.error('RPC Network Failure', e);
                        this.modalData.error = e?.message || '{{ __('pos.network_error') }}';
                        this.playSound('error');
                    } finally {
                        this.isSavingCustomer = false;
                    }
                },

                selectCategory(id) {
                    this.selectedCategoryId = id;
                    this.$wire.set('categoryId', id);
                },

                roundQty(value, allowedDecimals = 0) {
                    const num = Number(value);
                    if (!Number.isFinite(num)) {
                        return 0;
                    }
                    const decimals = Math.max(0, Math.min(3, parseInt(allowedDecimals, 10) || 0));
                    const factor = Math.pow(10, decimals);
                    return Math.round((num + Number.EPSILON) * factor) / factor;
                },

                addToCart(product) {
                    if (product.is_active === false) {
                        this.playSound('error');
                        return { added: false, reason: 'inactive' };
                    }

                    const allowDecimals = !!product.allow_decimals;
                    const allowedDecimals = allowDecimals
                        ? Math.max(1, Math.min(3, parseInt(product.allowed_decimals, 10) || 3))
                        : 0;

                    if (product.stock !== undefined && (product.stock <= 0 || (!allowDecimals && product.stock < 1))) {
                        this.playSound('warning');
                        return { added: false, reason: 'out_of_stock', stock: Math.max(0, product.stock) };
                    }

                    const existing = this.cart.find(item => item.variant_id === product.id);
                    if (existing) {
                        if (product.stock !== undefined) {
                            existing.stock = product.stock;
                        }
                        existing.allow_decimals = allowDecimals;
                        existing.allowed_decimals = allowedDecimals;

                        if (existing.stock !== undefined && existing.qty >= existing.stock) {
                            this.playSound('warning');
                            return { added: false, reason: 'stock_limit', qty: existing.qty, stock: existing.stock };
                        }

                        let nextQty = this.roundQty(existing.qty + 1, allowedDecimals);
                        if (existing.stock !== undefined && nextQty > existing.stock) {
                            if (!allowDecimals) {
                                this.playSound('warning');
                                return { added: false, reason: 'stock_limit', qty: existing.qty, stock: existing.stock };
                            }
                            nextQty = this.roundQty(existing.stock, allowedDecimals);
                            if (nextQty <= existing.qty) {
                                this.playSound('warning');
                                return { added: false, reason: 'stock_limit', qty: existing.qty, stock: existing.stock };
                            }
                        }

                        existing.qty = nextQty;
                        this.playSound('scan_add');
                        return { added: true, qty: existing.qty, stock: existing.stock };
                    }

                    const initialQty = (allowDecimals && product.stock !== undefined && product.stock > 0 && product.stock < 1)
                        ? this.roundQty(product.stock, allowedDecimals)
                        : 1;

                    this.cart.unshift({
                        variant_id: product.id,
                        name: product.name,
                        retail_price: parseFloat(product.price) || 0,
                        wholesale_price: parseFloat(product.wholesale_price) || parseFloat(product.price) || 0,
                        priceType: 'retail', // default
                        wholesale_enabled: !!product.wholesale_enabled,
                        retail_is_price_negotiable: !!product.retail_is_price_negotiable,
                        min_retail_price: parseFloat(product.min_retail_price) || 0,
                        wholesale_is_price_negotiable: !!product.wholesale_is_price_negotiable,
                        min_wholesale_price: parseFloat(product.min_wholesale_price) || 0,
                        wholesale_qty_threshold: parseFloat(product.wholesale_qty_threshold) || 0,
                        stock: product.stock !== undefined ? product.stock : 999999,
                        uom_name: product.uom_name || '',
                        allow_decimals: allowDecimals,
                        allowed_decimals: allowedDecimals,
                        qty: initialQty,
                        discountType: 'fixed',
                        discountAmount: 0,
                        is_active: product.is_active !== false,
                    });
                    this.playSound('scan_add');
                    return { added: true, qty: initialQty, stock: product.stock };
                },

                handleBarcodeEnter(e) {
                    if (e.isComposing || e.keyCode === 229) {
                        return;
                    }
                    e.preventDefault();

                    const normalized = window.PosBarcodeScanner.normalize(this.barcodeQuery);
                    this.barcodeQuery = '';
                    if (!normalized) {
                        return;
                    }

                    this.enqueueBarcodeScan(normalized, {
                        source: 'barcode_input',
                    });
                },

                handleBarcodeEscape(e) {
                    if (this.activeModal || this.showSuccessModal) {
                        return;
                    }
                    if (this.barcodeQuery.length > 0) {
                        e.preventDefault();
                        e.stopPropagation();
                        this.clearBarcodeInput();
                    }
                },

                clearBarcodeInput() {
                    this.barcodeQuery = '';
                    this.focusBarcode();
                },

                triggerManualScanButton() {
                    if (!this.storeId) {
                        this.showScanFeedback('error', @js(__('pos.select_store_first')));
                        this.playSound('error');
                        return;
                    }

                    const normalized = window.PosBarcodeScanner.normalize(this.barcodeQuery);
                    this.barcodeQuery = '';
                    if (!normalized) {
                        this.showScanFeedback('error', @js(__('pos.barcode_empty')));
                        this.playSound('error');
                        this.focusBarcode();
                        return;
                    }

                    this.enqueueBarcodeScan(normalized, { source: 'barcode_button' });
                },

                handleSearchInput() {
                    if (this._searchDebounceTimer) {
                        clearTimeout(this._searchDebounceTimer);
                    }
                    this._searchDebounceTimer = setTimeout(() => {
                        this._searchDebounceTimer = null;
                        this.$wire.set('search', this.searchQuery);
                    }, 500);
                },

                flushSearchImmediately() {
                    if (this._searchDebounceTimer) {
                        clearTimeout(this._searchDebounceTimer);
                        this._searchDebounceTimer = null;
                    }
                    this.$wire.set('search', this.searchQuery);
                },

                clearSearchInput() {
                    if (this._searchDebounceTimer) {
                        clearTimeout(this._searchDebounceTimer);
                        this._searchDebounceTimer = null;
                    }
                    this.searchQuery = '';
                    if (this.$wire.search) {
                        this.$wire.set('search', '');
                    }
                    this.focusBarcode();
                },

                handleSearchEscape(e) {
                    if (this.activeModal || this.showSuccessModal) {
                        return;
                    }
                    if (this.searchQuery.length > 0 || Boolean(this.$wire.search)) {
                        e.preventDefault();
                        e.stopPropagation();
                        this.clearSearchInput();
                    }
                },

                resetCatalogFilters() {
                    if (this.selectedCategoryId !== null) {
                        this.selectedCategoryId = null;
                        this.$wire.set('categoryId', null);
                    }
                    this.clearSearchInput();
                },

                handleUnavailableCardClick(reason, name) {
                    if (reason === 'inactive') {
                        this.playSound('error');
                        const msg = @js(__('pos.barcode_product_inactive', ['name' => '__NAME__']))
                            .replace('__NAME__', name);
                        this.showScanFeedback('error', msg);
                        return;
                    }

                    this.playSound('warning');
                    const msg = @js(__('pos.barcode_out_of_stock', ['name' => '__NAME__']))
                        .replace('__NAME__', name);
                    this.showScanFeedback('warning', msg);
                },

                enqueueBarcodeScan(code, meta = {}) {
                    const normalized = window.PosBarcodeScanner.normalize(code);
                    if (!normalized) {
                        return;
                    }

                    this.scanQueue.push({
                        code: normalized,
                        source: meta.source || 'barcode_input',
                    });

                    this.processScanQueue();
                },

                async processScanQueue() {
                    if (this.isScanning) {
                        return;
                    }
                    this.isScanning = true;

                    try {
                        while (this.scanQueue.length > 0) {
                            const entry = this.scanQueue.shift();
                            await this.executeBarcodeLookup(entry);
                        }
                    } finally {
                        this.isScanning = false;
                    }
                },

                async executeBarcodeLookup({ code, source }) {
                    const isBarcodeInputOrigin = source !== 'global_wedge';

                    try {
                        const response = await this.$wire.scanBarcode(code);

                        if (response?.success && response?.data?.product) {
                            const product = response.data.product;
                            const result = this.addToCart(product);
                            if (isBarcodeInputOrigin) {
                                this.focusBarcode();
                            }

                            if (result.added) {
                                this.highlightScannedCartItem(product.id);
                                const addedMsg = @js(__('pos.barcode_added', ['name' => '__NAME__', 'qty' => '__QTY__']))
                                    .replace('__NAME__', product.name)
                                    .replace('__QTY__', result.qty);
                                this.showScanFeedback('success', addedMsg);
                            } else if (result.reason === 'stock_limit') {
                                const limitMsg = @js(__('pos.barcode_stock_limit_reached', ['name' => '__NAME__', 'stock' => '__STOCK__']))
                                    .replace('__NAME__', product.name)
                                    .replace('__STOCK__', result.stock);
                                this.showScanFeedback('warning', limitMsg);
                            } else if (result.reason === 'out_of_stock') {
                                const oosMsg = @js(__('pos.barcode_out_of_stock', ['name' => '__NAME__']))
                                    .replace('__NAME__', product.name);
                                this.showScanFeedback('warning', oosMsg);
                            }
                            return;
                        }

                        const status = response?.data?.status;
                        const message = response?.message || @js(__('pos.unexpected_error'));

                        if (status === 'out_of_stock') {
                            this.playSound('warning');
                            this.showScanFeedback('warning', message);
                            if (isBarcodeInputOrigin) {
                                this.focusBarcode();
                            }
                            return;
                        }

                        this.playSound('error');
                        this.showScanFeedback('error', message);
                        if (isBarcodeInputOrigin) {
                            this.focusBarcode();
                        }
                    } catch (e) {
                        console.error('POS Barcode Scan Failed', e);
                        this.playSound('error');
                        this.showScanFeedback('error', e?.message || @js(__('pos.network_error')));
                        if (isBarcodeInputOrigin) {
                            this.focusBarcode();
                        }
                    }
                },

                highlightScannedCartItem(variantId) {
                    this.lastScannedVariantId = variantId;
                    if (this._scanHighlightTimer) {
                        clearTimeout(this._scanHighlightTimer);
                    }
                    this.$nextTick(() => {
                        document.getElementById('cart-item-' + variantId)?.scrollIntoView({
                            behavior: 'smooth',
                            block: 'nearest',
                        });
                    });
                    this._scanHighlightTimer = setTimeout(() => {
                        this.lastScannedVariantId = null;
                        this._scanHighlightTimer = null;
                    }, 1200);
                },

                showScanFeedback(type, message) {
                    const duration = this.scanFeedbackDurations[type] ?? 8000;
                    this.scanFeedback = { type, message };
                    this._scanFeedbackRemainingMs = duration;
                    this._startScanFeedbackTimer(duration);
                },

                _startScanFeedbackTimer(durationMs) {
                    if (this._scanFeedbackTimer) {
                        clearTimeout(this._scanFeedbackTimer);
                        this._scanFeedbackTimer = null;
                    }
                    if (durationMs <= 0) {
                        this.clearScanFeedback();
                        return;
                    }
                    this._scanFeedbackStartedAt = Date.now();
                    this._scanFeedbackTimer = setTimeout(() => {
                        this.clearScanFeedback();
                    }, durationMs);
                },

                pauseScanFeedbackTimer() {
                    if (!this.scanFeedback || !this._scanFeedbackTimer) {
                        return;
                    }
                    clearTimeout(this._scanFeedbackTimer);
                    this._scanFeedbackTimer = null;
                    const elapsed = Date.now() - this._scanFeedbackStartedAt;
                    this._scanFeedbackRemainingMs = Math.max(1000, this._scanFeedbackRemainingMs - elapsed);
                },

                resumeScanFeedbackTimer() {
                    if (!this.scanFeedback || this._scanFeedbackTimer) {
                        return;
                    }
                    this._startScanFeedbackTimer(this._scanFeedbackRemainingMs || 3000);
                },

                clearScanFeedback() {
                    if (this._scanFeedbackTimer) {
                        clearTimeout(this._scanFeedbackTimer);
                        this._scanFeedbackTimer = null;
                    }
                    this._scanFeedbackRemainingMs = 0;
                    this._scanFeedbackStartedAt = 0;
                    this.scanFeedback = null;
                },

                resetWedgeBuffer() {
                    this._wedgeBuffer = '';
                    this._wedgeLastKeyTs = 0;
                    if (this._wedgeResetTimer) {
                        clearTimeout(this._wedgeResetTimer);
                        this._wedgeResetTimer = null;
                    }
                },

                resetScannerState(syncWire = true) {
                    if (this._searchDebounceTimer) {
                        clearTimeout(this._searchDebounceTimer);
                        this._searchDebounceTimer = null;
                    }
                    if (this._scanHighlightTimer) {
                        clearTimeout(this._scanHighlightTimer);
                        this._scanHighlightTimer = null;
                    }
                    this.clearScanFeedback();
                    this.resetWedgeBuffer();
                    this.scanQueue = [];
                    this.lastScannedVariantId = null;
                    this.barcodeQuery = '';
                    this.searchQuery = '';
                    if (syncWire && this.$wire?.search) {
                        this.$wire.set('search', '');
                    }
                },

                updateQty(index, delta) {
                    if (!this.cart[index]) return;
                    const item = this.cart[index];
                    const decimals = item.allow_decimals
                        ? Math.max(1, Math.min(3, parseInt(item.allowed_decimals, 10) || 3))
                        : 0;
                    let nextQty = this.roundQty(item.qty + delta, decimals);

                    if (nextQty <= 0) {
                        this.removeItem(index);
                        return;
                    }

                    if (delta > 0 && item.stock !== undefined) {
                        if (item.qty >= item.stock) {
                            this.playSound('warning');
                            return;
                        }
                        if (nextQty > item.stock) {
                            if (!item.allow_decimals) {
                                this.playSound('warning');
                                return;
                            }
                            nextQty = this.roundQty(item.stock, decimals);
                            if (nextQty <= item.qty) {
                                this.playSound('warning');
                                return;
                            }
                        }
                    }

                    item.qty = nextQty;
                    this.playSound(delta > 0 ? 'scan_add' : 'item_removed');

                    // Note: Do NOT silently switch wholesale to retail if qty < threshold!
                    // An inline warning is displayed and checkout is blocked until resolved.
                },

                setItemQty(index, rawValue, inputEl = null) {
                    if (!this.cart[index]) return;
                    const item = this.cart[index];
                    const parsed = Number(rawValue);

                    if (!Number.isFinite(parsed) || parsed <= 0) {
                        if (inputEl) {
                            inputEl.value = item.qty;
                        }
                        this.playSound('warning');
                        return;
                    }

                    const decimals = item.allow_decimals
                        ? Math.max(1, Math.min(3, parseInt(item.allowed_decimals, 10) || 3))
                        : 0;
                    let normalized = this.roundQty(parsed, decimals);

                    if (!item.allow_decimals && normalized < 1) {
                        normalized = 1;
                    }
                    if (item.allow_decimals && normalized <= 0) {
                        normalized = 1 / Math.pow(10, decimals);
                    }

                    item.qty = normalized;
                    if (inputEl) {
                        inputEl.value = normalized;
                    }

                    if (item.stock !== undefined && normalized > item.stock) {
                        this.playSound('warning');
                    } else {
                        this.playSound('scan_add');
                    }
                },

                togglePriceType(index, type) {
                    let item = this.cart[index];
                    item.priceType = type;
                    item.discountAmount = 0; // reset discount to avoid invalid state
                },

                removeItem(index) {
                    this.cart.splice(index, 1);

                    if (this.cart.length === 0) {
                        this.globalDiscountAmount = 0;
                        this.globalDiscountType = 'fixed';
                    }

                    this.playSound('item_removed');
                },

                confirmClearCart() {
                    if (this.cart.length === 0) return;
                    this.openModal('confirmClearCart');
                },

                confirmAndClearCart() {
                    this.clearCart();
                    this.closeModal();
                    this.playSound('item_removed');
                },

                clearCart() {
                    this.cart = [];
                    this.extraItems = [];
                    this.globalDiscountAmount = 0;
                    this.globalDiscountType = 'fixed';
                    this.shippingCost = 0;
                    this.shippingDestinationId = null;
                    this.shippingDestinationIsActive = true;
                    this.shippingAddress = '';
                    this.paymentMethod = 'cash';
                    this.selectCustomer(null);
                    this.unlinkResumedCart();
                },

                // Modal helpers
                defaultModalData() {
                    return window.createDefaultModalData();
                },
                openModal(name, data = {}) {
                    this.activeModal = name;
                    const defaults = this.defaultModalData();
                    const clonedData = JSON.parse(JSON.stringify(data));
                    this.modalData = {
                        ...defaults,
                        ...clonedData,
                        newItem: {
                            ...defaults.newItem,
                            ...(clonedData.newItem || {})
                        },
                        items: clonedData.items ? [...clonedData.items] : []
                    };
                },
                closeModal() {
                    this.activeModal = null;
                    this.shiftCloseResult = null;
                    this.modalData = this.defaultModalData();
                },

                // Cash Shift & Drawer Modals
                openOpenShiftModal() {
                    if (!this.storeId || this.activeShift) return;
                    this.shiftCloseResult = null;
                    this.openModal('openShift', {
                        openingFloat: '0',
                        notes: '',
                        error: '',
                        errors: {}
                    });
                    this.$nextTick(() => document.getElementById('posOpeningFloatInput')?.focus());
                },

                async submitOpenShift() {
                    if (this.isSavingShift) return;
                    this.isSavingShift = true;
                    this.modalData.clearErrors();

                    try {
                        const response = await this.$wire.openCashShift({
                            opening_float: this.modalData.openingFloat === '' ? null : this.modalData.openingFloat,
                            notes: this.modalData.notes,
                        });

                        if (!window.RpcHandler.handle(response, this.modalData, ['opening_float', 'notes'])) {
                            this.playSound('error');
                            return;
                        }

                        this.closeModal();
                        this.playSound('action_success');
                    } catch (e) {
                        console.error('RPC Network Failure (openCashShift)', e);
                        this.modalData.error = e?.message || '{{ __('pos.network_error') }}';
                        this.playSound('error');
                    } finally {
                        this.isSavingShift = false;
                    }
                },

                openShiftDrawerModal(tab = 'movements') {
                    if (!this.storeId || !this.activeShift) return;
                    this.shiftDrawerTab = tab;
                    this.shiftCloseResult = null;
                    this.openModal('shiftDrawer', {
                        movementType: 'cash_in',
                        movementAmount: '',
                        movementReason: '',
                        actualCash: '',
                        closeNotes: '',
                        error: '',
                        errors: {}
                    });
                },

                closeShiftDrawerModal() {
                    this.shiftCloseResult = null;
                    this.closeModal();
                },

                async submitCashMovement() {
                    if (this.isSavingShift) return;
                    this.isSavingShift = true;
                    this.modalData.clearErrors();

                    try {
                        const response = await this.$wire.recordCashMovement({
                            type: this.modalData.movementType,
                            amount: this.modalData.movementAmount === '' ? null : this.modalData.movementAmount,
                            reason: this.modalData.movementReason,
                        });

                        if (!window.RpcHandler.handle(response, this.modalData, ['type', 'amount', 'reason'])) {
                            this.playSound('error');
                            return;
                        }

                        this.modalData.movementAmount = '';
                        this.modalData.movementReason = '';
                        this.playSound('action_success');
                    } catch (e) {
                        console.error('RPC Network Failure (recordCashMovement)', e);
                        this.modalData.error = e?.message || '{{ __('pos.network_error') }}';
                        this.playSound('error');
                    } finally {
                        this.isSavingShift = false;
                    }
                },

                async submitCloseShift() {
                    if (this.isSavingShift) return;
                    this.isSavingShift = true;
                    this.modalData.clearErrors();

                    try {
                        const response = await this.$wire.closeCashShift({
                            actual_cash: this.modalData.actualCash === '' ? null : this.modalData.actualCash,
                            notes: this.modalData.closeNotes,
                        });

                        if (!window.RpcHandler.handle(response, this.modalData, ['actual_cash', 'notes'])) {
                            this.playSound('error');
                            return;
                        }

                        this.shiftCloseResult = response.data || { show_summary: false, summary: null };
                        this.playSound('action_success');
                    } catch (e) {
                        console.error('RPC Network Failure (closeCashShift)', e);
                        this.modalData.error = e?.message || '{{ __('pos.network_error') }}';
                        this.playSound('error');
                    } finally {
                        this.isSavingShift = false;
                    }
                },

                // 1. Item Discount
                promptItemDiscount(index) {
                    const item = this.cart[index];
                    if (!item) return;

                    const isNegotiable = item.priceType === 'wholesale' ? !!item.wholesale_is_price_negotiable : !!item.retail_is_price_negotiable;
                    const unitPrice = this.getItemUnitPrice(item);
                    const minAllowed = this.getItemMinAllowedPrice(item);

                    this.openModal('itemDiscount', {
                        index: index,
                        name: item.name,
                        type: item.discountType || 'fixed',
                        amount: item.discountAmount || 0,
                        unitPrice: unitPrice,
                        isNegotiable: isNegotiable,
                        minAllowed: minAllowed,
                        error: ''
                    });
                },
                applyItemDiscount() {
                    const idx = this.modalData.index;
                    const parsed = this.parseNonNegativeNumber(this.modalData.amount);
                    if (!parsed.valid) {
                        this.modalData.error = @js(__('pos.invalid_discount_amount'));
                        this.playSound('warning');
                        return;
                    }
                    let amount = parsed.value;
                    if (this.modalData.type === 'percentage' && amount > 100) {
                        this.modalData.error = @js(__('pos.discount_percentage_exceeds_max'));
                        this.playSound('warning');
                        return;
                    }
                    let calculatedFixedDiscount = this.modalData.type === 'percentage'
                        ? (this.modalData.unitPrice * (amount / 100))
                        : amount;

                    let finalPrice = this.modalData.unitPrice - calculatedFixedDiscount;

                    if (amount > 0 && this.roundMoney(finalPrice) < this.roundMoney(this.modalData.minAllowed || 0)) {
                        this.modalData.error = `{{ __('pos.discount_exceeds_minimum') }} (${this.currencySymbol} ${(this.modalData.minAllowed || 0).toFixed(2)})`;
                        this.playSound('warning');
                        return; // Prevent applying
                    }

                    this.cart[idx].discountType = this.modalData.type;
                    this.cart[idx].discountAmount = amount;
                    this.closeModal();
                },

                // 2. Extra Items
                async openExtraItemsModal() {
                    if (this.extraItemPresets.length === 0) {
                        this.extraItemPresets = await this.$wire.getExtraItemPresets();
                    }
                    this.openModal('extraItems', {
                        items: [...this.extraItems],
                        newItem: { presetId: '', name: '', amount: '', action_type: 'addition', notes: '' },
                        error: ''
                    });
                },
                addExtraItem() {
                    this.modalData.error = '';
                    const newItem = { ...this.modalData.newItem };
                    const trimmedName = (newItem.name || '').trim();
                    if (!trimmedName) return;

                    const parsed = this.parseNonNegativeNumber(newItem.amount);
                    if (!parsed.valid || parsed.value <= 0) {
                        this.modalData.error = @js(__('pos.invalid_extra_item_amount'));
                        this.playSound('warning');
                        return;
                    }

                    newItem.name = trimmedName;
                    newItem.amount = parsed.value;
                    this.modalData.items.push(newItem);

                    // Reset inputs
                    this.modalData.newItem = {
                        presetId: '',
                        name: '',
                        amount: '',
                        action_type: 'addition',
                        notes: ''
                    };
                },
                removeExtraItem(idx) {
                    this.modalData.items.splice(idx, 1);
                },
                applyExtraItems() {
                    this.extraItems = [...this.modalData.items];
                    this.closeModal();
                },

                // 3. Global Discount
                openGlobalDiscountModal() {
                    if (this.cart.length === 0) return;

                    this.openModal('globalDiscount', {
                        type: this.globalDiscountType,
                        amount: this.globalDiscountAmount,
                        subtotal: this.cartSubtotalAfterItemsDiscount,
                        minAllowedTotal: this.cartMinAllowedTotal,
                        error: ''
                    });
                },
                applyGlobalDiscount() {
                    const parsed = this.parseNonNegativeNumber(this.modalData.amount);
                    if (!parsed.valid) {
                        this.modalData.error = @js(__('pos.invalid_discount_amount'));
                        this.playSound('warning');
                        return;
                    }
                    let amount = parsed.value;
                    if (this.modalData.type === 'percentage' && amount > 100) {
                        this.modalData.error = @js(__('pos.discount_percentage_exceeds_max'));
                        this.playSound('warning');
                        return;
                    }
                    if (this.modalData.type === 'fixed' && amount > this.modalData.subtotal) {
                        this.modalData.error = @js(__('pos.discount_exceeds_subtotal'));
                        this.playSound('warning');
                        return;
                    }
                    let calculatedFixedDiscount = this.modalData.type === 'percentage'
                        ? (this.modalData.subtotal * (amount / 100))
                        : amount;

                    let finalTotal = this.modalData.subtotal - calculatedFixedDiscount;

                    if (amount > 0 && this.roundMoney(finalTotal) < this.roundMoney(this.modalData.minAllowedTotal || 0)) {
                        this.modalData.error = `{{ __('pos.discount_exceeds_minimum_total') }} (${this.currencySymbol} ${(this.modalData.minAllowedTotal || 0).toFixed(2)})`;
                        this.playSound('warning');
                        return;
                    }

                    this.globalDiscountType = this.modalData.type;
                    this.globalDiscountAmount = amount;
                    this.closeModal();
                },

                // 4. Shipping
                openShippingModal() {
                    this.showNewDestinationForm = false;
                    this.newDestination = { name: '', cost: 0 };
                    this.openModal('shipping', {
                        destinationId: this.shippingDestinationId ? String(this.shippingDestinationId) : '',
                        cost: this.shippingCost,
                        address: this.shippingAddress || '',
                        error: '',
                        errors: {}
                    });
                },
                onShippingDestinationChange(val) {
                    this.modalData.destinationId = val ? String(val) : '';
                    this.modalData.clearErrors();
                    if (val) {
                        const d = this.shippingDestinations.find(x => String(x.id) === String(val));
                        if (d) {
                            this.modalData.cost = parseFloat(d.cost) || 0;
                            this.modalData.address = d.name || '';
                        }
                    } else {
                        this.modalData.cost = 0;
                        this.modalData.address = '';
                    }
                },
                async saveNewDestination() {
                    if (!this.newDestination.name || this.isSavingDestination) return;
                    this.isSavingDestination = true;
                    this.modalData.clearErrors();

                    // todo uncomment this after manual checking the rpc response is working fine
                    {{--if (!this.storeId) {--}}
                    {{--    this.modalData.error = '{{ __('pos.select_store_first') }}';--}}
                    {{--    return;--}}
                    {{--}--}}

                    try {
                        const costVal = (this.newDestination.cost !== '' && this.newDestination.cost !== null && this.newDestination.cost !== undefined)
                            ? this.newDestination.cost
                            : null;

                        const response = await this.$wire.createShippingDestination({
                            name: this.newDestination.name,
                            cost: costVal,
                        });
                        if (!window.RpcHandler.handle(response, this.modalData, ['name', 'cost'])) {
                            this.playSound('error');
                            return;
                        }

                        const created = response.data;
                        this.modalData.destinationId = String(created.id);
                        this.modalData.cost = parseFloat(created.cost) || 0;
                        this.modalData.address = created.name;
                        this.newDestination = { name: '', cost: 0 };
                        this.showNewDestinationForm = false;
                        this.playSound('action_success');

                        this.$nextTick(() => {
                            const selectEl = document.getElementById('shippingDestinationSelect');
                            if (selectEl) selectEl.value = String(created.id);
                        });

                    } catch (e) {
                        console.error('RPC Network Failure', e);
                        this.modalData.error = e?.message || '{{ __('pos.network_error') }}';
                        this.playSound('error');
                    } finally {
                        this.isSavingDestination = false;
                    }
                },
                applyShipping() {
                    this.modalData.error = '';
                    const parsed = this.parseNonNegativeNumber(this.modalData.cost);
                    if (!parsed.valid) {
                        if (parsed.isEmpty) {
                            this.modalData.error = @js(__('pos.cost_required'));
                        } else if (parsed.isNegative) {
                            this.modalData.error = @js(__('pos.cost_must_be_positive'));
                        } else {
                            this.modalData.error = @js(__('pos.cost_must_be_number'));
                        }
                        this.playSound('warning');
                        return;
                    }
                    let cost = parsed.value;
                    let destId = this.modalData.destinationId ? parseInt(this.modalData.destinationId) : null;

                    if (cost > 0 && !destId) {
                        this.modalData.error = '{{ __('pos.shipping_destination_required') }}';
                        this.playSound('warning');
                        return;
                    }

                    this.shippingCost = cost;
                    this.shippingDestinationId = destId;
                    this.shippingDestinationIsActive = !destId || this.shippingDestinations.some(d => parseInt(d.id) === destId);
                    this.shippingAddress = this.modalData.address || '';
                    this.closeModal();
                },

                focusBarcode() {
                    document.getElementById('barcodeInput')?.focus();
                },

                focusSearch() {
                    document.getElementById('searchInput')?.focus();
                },

                toggleFullscreen() {
                    if (!document.fullscreenElement) {
                        document.documentElement.requestFullscreen().catch(err => {
                            console.warn("Fullscreen API failed", err);
                        });
                    } else if (document.exitFullscreen) {
                        document.exitFullscreen();
                    }
                },

                playSound(type) {
                    window.PosSoundEngine?.play(type);
                },

                toggleSoundMute() {
                    if (!window.PosSoundEngine) return;
                    this.isSoundMuted = window.PosSoundEngine.toggleMute();
                    if (!this.isSoundMuted) {
                        this.playSound('scan_add');
                    }
                },

                // Checkout Modal Methods
                openCheckoutModal() {
                    if (this.cart.length === 0 || this.isProcessing || this.hasInvalidCartItems) return;
                    if (this.isCheckoutBlockedByShift) {
                        this.playSound('warning');
                        @if ($this->canManageOwnShift)
                            this.openOpenShiftModal();
                        @endif
                        return;
                    }
                    const initialMethod = this.enabledPaymentMethods.includes(this.paymentMethod) ? this.paymentMethod : 'cash';
                    this.checkoutModalData = {
                        paymentMethod: initialMethod,
                        amountTendered: Math.round(this.cartTotal * 100) / 100,
                        printReceipt: true,
                    };
                    this.openModal('checkout');
                },

                selectCheckoutPaymentMethod(method) {
                    if (!this.enabledPaymentMethods.includes(method)) return;
                    this.checkoutModalData.paymentMethod = method;
                    if (method === 'cash') {
                        const tendered = parseFloat(this.checkoutModalData.amountTendered) || 0;
                        if (tendered < this.cartTotal) {
                            this.checkoutModalData.amountTendered = Math.round(this.cartTotal * 100) / 100;
                        }
                    }
                },

                setExactTendered() {
                    this.checkoutModalData.amountTendered = Math.round(this.cartTotal * 100) / 100;
                },

                addTenderedDenomination(amount) {
                    const current = parseFloat(this.checkoutModalData.amountTendered) || 0;
                    this.checkoutModalData.amountTendered = Math.round((current + amount) * 100) / 100;
                },

                submitCheckout() {
                    if (this.isCheckoutBlocked) return;
                    this.paymentMethod = this.checkoutModalData.paymentMethod;
                    this.closeModal();
                    this.processPayment();
                },

                processPayment() {
                    if (this.cart.length === 0 || this.isProcessing || this.hasInvalidCartItems || this.isCheckoutBlockedByShift) return;
                    this.isProcessing = true;

                    this.$wire.processCheckout(this.buildFormattedCart(), this.buildCheckoutMetaData()).catch(() => {
                        this.playSound('error');
                    }).finally(() => {
                        this.isProcessing = false;
                    });
                },

                openHoldModal() {
                    if (this.cart.length === 0 || this.isProcessing) return;
                    if (this.hasInvalidCartItems) {
                        this.playSound('warning');
                        return;
                    }
                    this.holdReferenceInput = this.resumedHoldReference || '';
                    this.shouldPrintHeldSlip = false;
                    this.openModal('holdCart');
                    this.$nextTick(() => {
                        const input = document.getElementById('holdReferenceInput');
                        if (input) {
                            input.focus();
                            input.select();
                        }
                    });
                },

                confirmHoldCart(printSlip = false) {
                    this.shouldPrintHeldSlip = printSlip;
                    const ref = this.holdReferenceInput ? this.holdReferenceInput.trim() : '';
                    this.resumedHoldReference = ref;
                    this.closeModal();
                    this.holdCartAction();
                },

                holdCartAction() {
                    if (this.cart.length === 0 || this.isProcessing || this.hasInvalidCartItems) return;
                    this.isProcessing = true;

                    const ref = this.holdReferenceInput ? this.holdReferenceInput.trim() : (this.resumedHoldReference || null);

                    this.$wire.holdCart(this.buildFormattedCart(), this.buildCheckoutMetaData(ref)).catch(() => {
                        this.playSound('error');
                    }).finally(() => {
                        this.isProcessing = false;
                    });
                },

                handleCheckoutSuccess(detail) {
                    this.completedInvoiceNumber = detail?.invoice_number || '';
                    this.completedInvoiceTotal = detail?.total || this.cartTotal;
                    const invoiceId = detail?.invoice_id;

                    if (this.checkoutModalData?.printReceipt && invoiceId && @js($this->canPrintReceipt)) {
                        const printFrame = document.getElementById('receiptPrintFrame');
                        if (printFrame) {
                            printFrame.src = this.getPrintInvoiceUrl(invoiceId);
                        }
                    }

                    this.showSuccessModal = true;
                    this.clearCart();
                    this.playSound('checkout_success');
                },

                closeSuccessModal() {
                    this.showSuccessModal = false;
                    this.focusBarcode();
                },

                handleCartHeld(detail) {
                    const invoiceId = detail?.invoice_id;
                    if (this.shouldPrintHeldSlip && invoiceId) {
                        this.printDraftSlip(invoiceId);
                    }
                    if (!this.pendingResumeDraftId) {
                        this.clearCart();
                    }
                    this.playSound('action_success');
                    this.focusBarcode();
                },

                async openHeldInvoicesModal() {
                    if (!this.storeId) return;
                    this.heldInvoicesSearch = '';
                    this.isLoadingHeldInvoices = true;
                    this.openModal('heldCarts');

                    try {
                        const response = await this.$wire.getHeldInvoices();
                        if (response && response.success) {
                            this.heldInvoicesList = response.data || [];
                        } else {
                            console.error('Failed to load held invoices', response);
                            this.playSound('error');
                        }
                    } catch (e) {
                        console.error('Network error loading held invoices', e);
                        this.playSound('error');
                    } finally {
                        this.isLoadingHeldInvoices = false;
                    }
                },

                async searchHeldInvoices() {
                    this.isLoadingHeldInvoices = true;
                    try {
                        const query = (this.heldInvoicesSearch || '').trim();
                        const response = await this.$wire.getHeldInvoices(query);
                        if (response && response.success) {
                            this.heldInvoicesList = response.data || [];
                        } else {
                            console.error('Failed to search held invoices', response);
                            this.playSound('error');
                        }
                    } catch (e) {
                        console.error('Network error searching held invoices', e);
                        this.playSound('error');
                    } finally {
                        this.isLoadingHeldInvoices = false;
                    }
                },

                clearHeldSearch() {
                    this.heldInvoicesSearch = '';
                    this.searchHeldInvoices();
                },

                resumeHeldCart(invoiceId) {
                    if (this.cart.length > 0) {
                        this.pendingResumeDraftId = invoiceId;
                        this.playSound('warning');
                        this.openModal('cartConflict');
                    } else {
                        this.closeModal();
                        this.executeResumeDraft(invoiceId);
                    }
                },

                applyDraftToCart(draft) {
                    if (!draft) return;

                    // Clear current cart state without triggering modal resets
                    this.cart = [];
                    this.extraItems = [];

                    // Set draft invoice tracking metadata
                    this.resumedInvoiceId = draft.id;
                    this.resumedInvoiceNumber = draft.invoice_number;
                    this.resumedHoldReference = draft.hold_reference || '';

                    // Hydrate customer
                    this.selectedCustomerId = draft.customer_id;
                    this.selectedCustomerName = draft.customer_name || '{{ __('pos.walk_in') }}';
                    this.selectedCustomerIsActive = draft.customer_is_active !== false;

                    // Hydrate payment method (fallback to cash if a back-office draft used a disabled method like split)
                    this.paymentMethod = this.enabledPaymentMethods.includes(draft.payment_method) ? draft.payment_method : 'cash';

                    // Hydrate discounts
                    this.globalDiscountType = draft.global_discount_type || 'fixed';
                    this.globalDiscountAmount = parseFloat(draft.global_discount_amount) || 0;

                    // Hydrate shipping
                    this.shippingDestinationId = draft.shipping_destination_id;
                    this.shippingDestinationIsActive = draft.shipping_destination_is_active !== false;
                    this.shippingCost = parseFloat(draft.shipping_cost) || 0;
                    this.shippingAddress = draft.shipping_address || '';

                    // Hydrate extra items
                    this.extraItems = draft.extra_items || [];

                    // Hydrate cart lines
                    this.cart = (draft.cart_items || []).map(ci => ({
                        variant_id: ci.variant_id,
                        product_id: ci.product_id,
                        category_id: ci.category_id,
                        name: ci.name,
                        barcodes: ci.barcodes || [],
                        image: ci.image || null,
                        retail_price: ci.retail_price,
                        wholesale_price: ci.wholesale_price,
                        wholesale_enabled: ci.wholesale_enabled,
                        retail_is_price_negotiable: ci.retail_is_price_negotiable,
                        min_retail_price: ci.min_retail_price,
                        wholesale_is_price_negotiable: ci.wholesale_is_price_negotiable,
                        min_wholesale_price: ci.min_wholesale_price,
                        wholesale_qty_threshold: ci.wholesale_qty_threshold,
                        uom_name: ci.uom_name,
                        allow_decimals: !!ci.allow_decimals,
                        allowed_decimals: parseInt(ci.allowed_decimals, 10) || 0,
                        stock: ci.stock,
                        qty: ci.qty,
                        priceType: ci.priceType,
                        discountType: ci.discountType,
                        discountAmount: ci.discountAmount,
                        stock_warning: ci.stock_warning,
                        is_active: ci.is_active !== false,
                    }));

                    this.closeModal();
                    this.pendingResumeDraftId = null;
                    this.playSound('action_success');
                    this.focusBarcode();
                },

                async executeResumeDraft(invoiceId) {
                    this.isProcessing = true;
                    try {
                        const response = await this.$wire.fetchDraftInvoice(invoiceId);
                        if (!response || !response.success) {
                            console.error('Failed to resume draft invoice', response);
                            this.playSound('error');
                            return;
                        }

                        this.applyDraftToCart(response.data);
                    } catch (e) {
                        console.error('Error executing draft rehydration', e);
                        this.playSound('error');
                    } finally {
                        this.isProcessing = false;
                    }
                },

                async conflictHoldActiveAndResume() {
                    if (this.hasInvalidCartItems) return;

                    const nextDraftId = this.pendingResumeDraftId;
                    if (!nextDraftId) return;

                    this.closeModal();

                    if (this.cart.length === 0) {
                        await this.executeResumeDraft(nextDraftId);
                        return;
                    }

                    this.isProcessing = true;

                    try {
                        const response = await this.$wire.holdAndResumeDraft(
                            this.buildFormattedCart(),
                            this.buildCheckoutMetaData(),
                            nextDraftId
                        );
                        // Non-null held_invoice_id means Step 1 (hold) committed, even if Step 2 (resume) failed.
                        const heldInvoiceId = response?.data?.held_invoice_id ?? null;

                        if (heldInvoiceId && this.shouldPrintHeldSlip) {
                            this.printDraftSlip(heldInvoiceId);
                            this.shouldPrintHeldSlip = false;
                        }

                        if (!response || !response.success) {
                            if (heldInvoiceId) {
                                // Step 1 committed while Step 2 failed: clear active cart to avoid duplicate drafts.
                                this.clearCart();
                                this.pendingResumeDraftId = null;
                                this.playSound('warning');
                            } else {
                                // Step 1 failed: nothing was persisted, so keep active cart intact for correction.
                                console.error('Failed to hold current cart and resume draft', response);
                                this.playSound('error');
                            }
                            return;
                        }

                        this.applyDraftToCart(response.data?.resumed_draft);
                    } catch (e) {
                        console.error('Error holding current cart during conflict resolution', e);
                        this.playSound('error');
                    } finally {
                        this.isProcessing = false;
                    }
                },

                conflictDiscardActiveAndResume() {
                    const nextDraftId = this.pendingResumeDraftId;
                    this.closeModal();
                    this.clearCart();
                    if (nextDraftId) {
                        this.executeResumeDraft(nextDraftId);
                    }
                },

                unlinkResumedCart() {
                    this.resumedInvoiceId = null;
                    this.resumedInvoiceNumber = '';
                    this.resumedHoldReference = '';
                    this.pendingResumeDraftId = null;
                },

                confirmDiscardHeldCart(invoice) {
                    this.discardTargetInvoice = invoice;
                    this.openModal('confirmDiscard');
                },

                async executeDiscardDraft() {
                    if (!this.discardTargetInvoice) return;
                    const targetId = this.discardTargetInvoice.id;
                    this.isProcessing = true;

                    try {
                        const response = await this.$wire.discardDraftInvoice(targetId);
                        if (response && response.success) {
                            this.heldInvoicesList = this.heldInvoicesList.filter(inv => inv.id !== targetId);

                            if (this.resumedInvoiceId === targetId) {
                                this.clearCart();
                            }

                            this.playSound('item_removed');
                        } else {
                            this.playSound('error');
                        }
                    } catch (e) {
                        console.error('Error discarding held cart', e);
                        this.playSound('error');
                    } finally {
                        this.openModal('heldCarts');
                        this.discardTargetInvoice = null;
                        this.isProcessing = false;
                    }
                },

                getLangSwitchStorageKey() {
                    return `pos_lang_switch_state_${@js($this->user->company_id)}_${@js(auth()->id())}`;
                },

                async restoreLangSwitchState() {
                    const storageKey = this.getLangSwitchStorageKey();
                    const raw = sessionStorage.getItem(storageKey);
                    if (!raw) return;

                    sessionStorage.removeItem(storageKey);

                    try {
                        const saved = JSON.parse(raw);
                        if (!saved || saved.storeId != this.storeId) return;

                        if (Array.isArray(saved.cart)) this.cart = saved.cart;
                        if (Array.isArray(saved.extraItems)) this.extraItems = saved.extraItems;
                        if (saved.globalDiscountType) this.globalDiscountType = saved.globalDiscountType;
                        if (saved.globalDiscountAmount !== undefined) this.globalDiscountAmount = saved.globalDiscountAmount;
                        this.shippingDestinationId = saved.shippingDestinationId ?? null;
                        if (saved.shippingCost !== undefined) this.shippingCost = saved.shippingCost;
                        if (typeof saved.shippingAddress === 'string') this.shippingAddress = saved.shippingAddress;
                        this.selectedCustomerId = saved.selectedCustomerId ?? null;
                        if (this.selectedCustomerId && saved.selectedCustomerName) {
                            this.selectedCustomerName = saved.selectedCustomerName;
                        }
                        if (saved.paymentMethod) this.paymentMethod = saved.paymentMethod;
                        this.resumedInvoiceId = saved.resumedInvoiceId ?? null;
                        this.resumedInvoiceNumber = saved.resumedInvoiceNumber || '';
                        this.resumedHoldReference = saved.resumedHoldReference || '';
                        this.holdReferenceInput = saved.holdReferenceInput || '';

                        if (saved.selectedCategoryId) {
                            this.selectedCategoryId = saved.selectedCategoryId;
                            this.$wire.set('categoryId', saved.selectedCategoryId);
                        }

                        if (this.cart.length > 0) {
                            const variantIds = [...new Set(this.cart.map(item => item.variant_id).filter(Boolean))];
                            if (variantIds.length > 0) {
                                const response = await this.$wire.getLocalizedCartLabels(variantIds);
                                const localizedVariants = response?.success ? response.data?.variants : null;
                                if (localizedVariants) {
                                    this.cart = this.cart.map((item) => {
                                        const localized = localizedVariants[item.variant_id] ?? localizedVariants[String(item.variant_id)];
                                        if (!localized) return item;

                                        return {
                                            ...item,
                                            name: localized.name ?? item.name,
                                            uom_name: localized.uom_name ?? item.uom_name,
                                            allow_decimals: localized.allow_decimals ?? item.allow_decimals,
                                            allowed_decimals: localized.allowed_decimals ?? item.allowed_decimals,
                                            is_active: localized.is_active ?? item.is_active,
                                        };
                                    });
                                }
                            }
                        }
                    } catch (e) {
                        console.error('Failed to restore POS state after language switch', e);
                    }
                },

                async switchPosLanguage(targetLocale) {
                    if (this.isProcessing) return;

                    const payload = {
                        storeId: this.storeId,
                        cart: this.cart,
                        extraItems: this.extraItems,
                        globalDiscountType: this.globalDiscountType,
                        globalDiscountAmount: this.globalDiscountAmount,
                        shippingDestinationId: this.shippingDestinationId,
                        shippingCost: this.shippingCost,
                        shippingAddress: this.shippingAddress,
                        selectedCustomerId: this.selectedCustomerId,
                        selectedCustomerName: this.selectedCustomerName,
                        selectedCategoryId: this.selectedCategoryId,
                        paymentMethod: this.paymentMethod,
                        resumedInvoiceId: this.resumedInvoiceId,
                        resumedInvoiceNumber: this.resumedInvoiceNumber,
                        resumedHoldReference: this.resumedHoldReference,
                        holdReferenceInput: this.holdReferenceInput,
                    };

                    try {
                        sessionStorage.setItem(this.getLangSwitchStorageKey(), JSON.stringify(payload));
                    } catch (e) {
                        console.error('Failed to stash POS state before language switch', e);
                    }

                    this.isProcessing = true;
                    try {
                        await this.$wire.switchLocale(targetLocale);
                    } catch (e) {
                        this.isProcessing = false;
                    }
                },

                getPrintInvoiceUrl(invoiceId) {
                    const template = @js(route('invoice.print', ['type' => 'sale_invoice', 'id' => '__INVOICE_ID__']));
                    return template.replace('__INVOICE_ID__', invoiceId);
                },

                async openSaleReturnModal() {
                    if (!this.storeId) {
                        this.playSound('error');
                        if (typeof FilamentNotification !== 'undefined') {
                            new FilamentNotification()
                                .title(@js(__('pos.select_store_first')))
                                .danger()
                                .send();
                        }
                        return;
                    }

                    this.returnLookupResult = null;
                    this.recentReturnableInvoices = [];
                    this.isSearchingReturn = false;
                    this.isLoadingRecentReturns = true;
                    this.openModal('saleReturn', {
                        returnInvoiceNumber: '',
                        error: '',
                        errors: {}
                    });

                    this.$nextTick(() => {
                        document.getElementById('posReturnInvoiceInput')?.focus();
                    });

                    try {
                        const response = await this.$wire.getRecentReturnableInvoices();
                        if (response && response.success && Array.isArray(response.data?.invoices)) {
                            this.recentReturnableInvoices = response.data.invoices;
                        }
                    } catch (e) {
                        console.error('Error loading recent returnable invoices', e);
                    } finally {
                        this.isLoadingRecentReturns = false;
                    }
                },

                async lookupReturnInvoice() {
                    if (this.isSearchingReturn) return;

                    this.modalData.clearErrors();
                    this.returnLookupResult = null;
                    this.isSearchingReturn = true;

                    try {
                        const response = await this.$wire.lookupReturnableInvoice(this.modalData.returnInvoiceNumber || '');
                        if (window.RpcHandler.handle(response, this.modalData, ['invoice_number'])) {
                            this.returnLookupResult = response.data?.invoice || null;
                            this.playSound('scan_add');
                        } else {
                            this.playSound('error');
                        }
                    } catch (e) {
                        console.error('Error looking up returnable invoice', e);
                        this.modalData.error = @js(__('pos.unexpected_error'));
                        this.playSound('error');
                    } finally {
                        this.isSearchingReturn = false;
                    }
                },

                printDraftSlip(invoiceId) {
                    if (!invoiceId || !@js($this->canPrintReceipt)) return;
                    const printFrame = document.getElementById('receiptPrintFrame');
                    if (printFrame) {
                        printFrame.src = `${this.getPrintInvoiceUrl(invoiceId)}?_t=${Date.now()}`;
                    }
                }
            }));
        };

        if (typeof window.Alpine !== 'undefined') {
            window.registerPosSystemComponent();
        } else {
            document.addEventListener('alpine:init', window.registerPosSystemComponent, { once: true });
        }
    </script>
</div>
