<div wire:loading.class="opacity-65 transition-opacity duration-300" class="{{ $class }} bg-white rounded-2xl border border-[#E2E8F0] p-4 sm:p-5 shadow-xs flex flex-col lg:overflow-hidden">
    <div class="flex min-h-0 flex-1 flex-col gap-3 overflow-hidden">
        <section wire:key="circulation-student-{{ $scannedMember['id'] ?? 'none' }}" aria-label="Selected student" x-data="{ confirmChange: false }" class="shrink-0 rounded-xl border border-blue-200 bg-blue-50 p-4">
            @if($scannedMember)
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="min-w-0 flex-1 basis-48">
                        <h3 class="text-sm font-semibold text-[#102B70]">Student</h3>
                        <p class="mt-1 break-words text-lg font-bold leading-snug text-slate-900">{{ $scannedMember['name'] }}</p>
                    </div>
                    <button type="button" x-ref="changeStudent" @click="confirmChange = true; $nextTick(() => $refs.cancelChange.focus())" x-show="!confirmChange"
                        class="focus-pgpc min-h-11 shrink-0 rounded-lg border border-blue-200 bg-white px-3 py-2 text-sm font-semibold text-[#102B70] hover:bg-blue-100">Change student</button>
                </div>
                <dl class="mt-3 flex flex-wrap gap-x-6 gap-y-3 text-sm">
                    <div class="min-w-0">
                        <dt class="text-xs text-slate-600">Student ID</dt>
                        <dd class="mt-0.5 break-words font-semibold tabular-nums text-slate-900">{{ $scannedMember['school_id'] }}</dd>
                    </div>
                    <div class="min-w-0 flex-1 basis-32">
                        <dt class="text-xs text-slate-600">Program / year</dt>
                        <dd class="mt-0.5 break-words font-medium text-slate-900">{{ $scannedMember['course'] }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs text-slate-600">Library status</dt>
                        <dd class="mt-0.5 font-semibold {{ strtolower($scannedMember['status'] ?? '') === 'active' ? 'text-emerald-800' : 'text-red-800' }}">{{ $scannedMember['status'] }}</dd>
                    </div>
                </dl>
                <div x-show="confirmChange" x-cloak class="mt-3 border-t border-blue-200 pt-3">
                    <p class="text-sm leading-6 text-slate-700">Changing student clears the current {{ $mode === 'check-out' ? 'borrow' : 'return' }} list. Continue?</p>
                    <div class="mt-2 flex flex-wrap gap-2">
                        <button type="button" x-ref="cancelChange" @click="confirmChange = false; $nextTick(() => $refs.changeStudent.focus())"
                            class="focus-pgpc min-h-11 rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50">Keep student</button>
                        <button type="button" wire:click="$parent.clearMember" wire:loading.attr="disabled" wire:target="$parent.clearMember"
                            class="focus-pgpc min-h-11 rounded-lg bg-[#102B70] px-3 py-2 text-sm font-semibold text-white hover:bg-[#071943] disabled:opacity-50">Clear and change student</button>
                    </div>
                </div>
            @else
                <h3 class="text-sm font-semibold text-[#102B70]">No student selected</h3>
                <p class="mt-1 text-sm leading-6 text-slate-600">Scan or enter a student ID above to load their account.</p>
            @endif
            @if($scannedMember['reservations_blocked'] ?? false)
                <p class="mt-3 border-t border-blue-200 pt-3 text-sm leading-6 text-amber-900">This student cannot reserve items. Circulation remains available.</p>
            @endif
        </section>
        <!-- Card Header (shrink-0) -->
        <div class="flex justify-between items-center shrink-0">
            <h3 class="text-xs font-bold text-[#334155] uppercase tracking-wider">{{ $displayTitle }} ({{ count($borrowedBooks ?? []) }})</h3>
        </div>

        <!-- Table Wrapper (flex-1 overflow-y-auto) -->
        <div tabindex="0" role="region" aria-label="{{ $displayTitle }}" class="min-h-0 overflow-x-auto flex-1 overflow-y-auto border border-[#E2E8F0] rounded-xl bg-white custom-scrollbar">
            <table class="circulation-table w-full text-left border-collapse">
                <!-- Table Header: visible on md and up, hidden on mobile -->
                <thead class="hidden md:table-header-group sticky top-0 bg-[#F8FAFC] z-10 border-b border-[#E2E8F0]">
                    <tr class="text-xs font-bold text-[#475569] uppercase tracking-wider">
                        <th scope="col" class="py-3 px-4 w-[42%]">Item</th>
                        <th scope="col" class="py-3 px-4 w-[20%]">{{ $mode === 'check-out' ? 'Added On' : 'Borrowed On' }}</th>
                        <th scope="col" class="py-3 px-4 w-[20%]">Due Date</th>
                        <th scope="col" class="py-3 px-4 w-[18%] text-right">{{ $mode === 'check-out' ? 'Action' : 'Status' }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-[#E2E8F0] text-sm text-[#0F172A]">
                    @forelse($borrowedBooks ?? [] as $item)
                        @php
                            $isReturned = ($item['status'] ?? '') === 'Returned';
                            $isOverdue = !empty($item['is_overdue']) || !empty($item['overdue_days']);
                            $isSelected = ($selectedAccession ?? null) === ($item['accession'] ?? null);
                        @endphp
                        <tr @click="$dispatch('select-table-book', { accession: '{{ $item['accession'] ?? '' }}' })"
                            class="align-middle transition-colors cursor-pointer {{ $isSelected ? 'bg-[#EFF6FF] ring-1 ring-inset ring-[#102B70]/30 shadow-2xs' : ($isReturned ? 'bg-[#EFF6FF]/40 hover:bg-[#EFF6FF]/60' : 'hover:bg-[#F8FAFC]') }}"
                        >
                            <!-- Mobile Card Cell (visible on mobile < 768px, hidden on md+) -->
                            <td colspan="4" class="circulation-mobile-cell block md:hidden p-3.5 border-b border-[#E2E8F0] last:border-b-0">
                                <div class="flex flex-col gap-2.5">
                                    <!-- Top Section: Item Name, Author, Accession & Action/Status -->
                                    <div class="flex items-start justify-between gap-2.5">
                                        <div class="flex flex-col min-w-0 flex-1">
                                            <span class="circulation-item-title font-bold text-sm text-[#0F172A] leading-snug" title="{{ $item['book'] }}">
                                                {{ $item['book'] }}
                                            </span>
                                            <span class="text-xs text-[#475569] mt-0.5 truncate">
                                                {{ $item['author'] ?? 'Unknown Author' }}
                                            </span>
                                            <span class="text-[11px] text-[#64748B] tabular-nums mt-0.5">
                                                Accession: <span class="font-mono text-[#0F172A] font-semibold">{{ $item['accession'] ?? 'N/A' }}</span>
                                            </span>
                                        </div>

                                        <!-- Action button (check-out) or Status badge (check-in) -->
                                        <div class="shrink-0 flex items-center pt-0.5">
                                            @if($mode === 'check-out')
                                                <button type="button"
                                                        @click.stop="$dispatch('remove-checkout-book', { accession: '{{ $item['accession'] ?? '' }}' })"
                                                        class="h-8 px-3 border border-[#FECACA] bg-white hover:bg-[#FEF2F2] text-[#B91C1C] rounded-lg text-xs font-bold transition-all shadow-2xs focus:outline-none focus:ring-2 focus:ring-[#B91C1C]/20 cursor-pointer"
                                                        aria-label="Remove {{ $item['book'] }} from borrow queue">
                                                    Remove
                                                </button>
                                            @else
                                                @if($isReturned)
                                                    <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-md text-[11px] font-bold bg-[#DCFCE7] text-[#15803D] border border-[#BBF7D0]">
                                                        <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"></path>
                                                        </svg>
                                                        Returned
                                                    </span>
                                                @elseif($isOverdue)
                                                    <span class="inline-flex items-center px-2 py-0.5 text-[11px] font-bold bg-[#FEF2F2] text-[#B91C1C] border border-[#FECACA] rounded-md">
                                                        Overdue{{ !empty($item['overdue_days']) ? ' · ' . $item['overdue_days'] . 'd' : '' }}
                                                    </span>
                                                @else
                                                    <span class="inline-flex items-center px-2 py-0.5 text-[11px] font-semibold text-[#475569] bg-slate-100 rounded-md">
                                                        Active Loan
                                                    </span>
                                                @endif
                                            @endif
                                        </div>
                                    </div>

                                    <!-- Bottom Section: Dates bar -->
                                    <div class="flex flex-wrap items-center justify-between gap-2 pt-2 border-t border-slate-100 text-xs text-[#64748B]">
                                        <div class="flex items-center gap-1">
                                            <span class="font-medium text-slate-500">{{ $mode === 'check-out' ? 'Added:' : 'Borrowed:' }}</span>
                                            <span class="font-semibold text-slate-700 tabular-nums">
                                                {{ $item['borrowed_on'] ?? $item['added_on'] ?? now()->format('M d, Y') }}
                                            </span>
                                        </div>
                                        <div class="flex items-center gap-1">
                                            <span class="font-medium text-slate-500">Due:</span>
                                            <span class="font-bold {{ $isOverdue ? 'text-[#B91C1C]' : 'text-slate-800' }} tabular-nums">
                                                {{ $mode === 'check-out' ? 'See borrow summary' : ($item['due_date'] ?? 'N/A') }}
                                            </span>
                                        </div>
                                    </div>
                                    @if($mode === 'check-in' && !$isReturned && !empty($item['transaction_id']))
                                        <button type="button" @click.stop="$dispatch('report-lost', { loanId: {{ (int) $item['transaction_id'] }} })" class="self-start rounded-lg border border-amber-300 px-3 py-2 text-xs font-semibold text-amber-800 hover:bg-amber-50">Report lost</button>
                                    @endif
                                </div>
                            </td>

                            <!-- Desktop Cells (visible on md+, hidden on mobile < 768px) -->
                            <td class="circulation-desktop-cell hidden md:table-cell py-3 px-2 sm:px-3 align-top">
                                <div class="flex items-start gap-3">
                                    <div class="flex flex-col min-w-0">
                                        <span class="circulation-item-title font-bold text-sm text-[#0F172A] leading-snug" title="{{ $item['book'] }}">{{ $item['book'] }}</span>
                                        <span class="text-xs text-[#475569] mt-0.5 break-words">{{ $item['author'] ?? 'Unknown Author' }}</span>
                                        <span class="text-xs text-[#64748B] tabular-nums mt-0.5">Accession: <span class="font-mono text-[#0F172A] font-semibold">{{ $item['accession'] ?? 'N/A' }}</span></span>
                                    </div>
                                </div>
                            </td>
                            <td class="circulation-desktop-cell hidden md:table-cell py-3 px-2 sm:px-3 align-top text-xs font-semibold text-[#475569] tabular-nums">
                                {{ $item['borrowed_on'] ?? $item['added_on'] ?? now()->format('M d, Y') }}
                            </td>
                            <td class="circulation-desktop-cell hidden md:table-cell py-3 px-2 sm:px-3 align-top text-xs font-semibold text-[#475569] tabular-nums">
                                {{ $mode === 'check-out' ? 'See borrow summary' : ($item['due_date'] ?? 'N/A') }}
                            </td>
                            <td class="circulation-desktop-cell hidden md:table-cell py-3 px-2 sm:px-3 align-top text-right">
                                @if($mode === 'check-out')
                                    <button type="button"
                                            @click.stop="$dispatch('remove-checkout-book', { accession: '{{ $item['accession'] ?? '' }}' })"
                                            class="h-8 px-3 border border-[#FECACA] bg-white hover:bg-[#FEF2F2] text-[#B91C1C] rounded-lg text-xs font-bold transition-all shadow-2xs focus:outline-none focus:ring-2 focus:ring-[#B91C1C]/20"
                                            aria-label="Remove {{ $item['book'] }} from borrow queue">
                                        Remove
                                    </button>
                                @else
                                    @if($isReturned)
                                        <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-md text-xs font-bold bg-[#DCFCE7] text-[#15803D] border border-[#BBF7D0]">
                                            <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"></path>
                                            </svg>
                                            Returned
                                        </span>
                                    @elseif($isOverdue)
                                        <span class="inline-flex items-center px-2.5 py-1 text-xs font-bold bg-[#FEF2F2] text-[#B91C1C] border border-[#FECACA] rounded-md">
                                            Overdue{{ !empty($item['overdue_days']) ? ' · ' . $item['overdue_days'] . ' ' . Str::plural('day', $item['overdue_days']) : '' }}
                                        </span>
                                    @else
                                        <span class="inline-flex items-center px-2.5 py-1 text-xs font-semibold text-[#475569] bg-slate-100 rounded-md">
                                            Active Loan
                                        </span>
                                    @endif
                                    @if(!$isReturned && !empty($item['transaction_id']))
                                        <button type="button" @click.stop="$dispatch('report-lost', { loanId: {{ (int) $item['transaction_id'] }} })" class="mt-2 block ml-auto rounded-lg border border-amber-300 px-3 py-2 text-xs font-semibold text-amber-800 hover:bg-amber-50">Report lost</button>
                                    @endif
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4" class="py-14 text-center text-xs text-[#64748B] font-medium leading-relaxed bg-[#F8FAFC]">
                                {{ $mode === 'check-out' ? 'No items added to borrow queue.' : 'No active borrowed items on account.' }}
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
