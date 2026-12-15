<div class="relative">
    <button
        type="button"
        wire:click="toggle"
        class="inline-flex items-center gap-2 px-3 py-1.5 rounded-xl bg-blue-50 hover:bg-blue-100 text-blue-700 border border-blue-200 text-xs font-semibold transition-colors cursor-pointer"
        aria-label="Ouvrir l'Assistant DocPilot"
    >
        <x-ui.icon name="sparkles" class="w-4 h-4 text-blue-600" />
        <span class="hidden sm:inline">Assistant</span>
    </button>

    @if ($open)
        <div
            class="fixed inset-0 z-50 flex justify-end bg-slate-900/40 backdrop-blur-[1px]"
            wire:keydown.escape.window="$set('open', false)"
        >
            <div class="flex-1" wire:click="$set('open', false)"></div>

            <aside
                role="dialog"
                aria-modal="true"
                aria-label="Assistant DocPilot"
                class="w-full max-w-md bg-white h-full shadow-2xl border-l border-slate-200 flex flex-col"
            >
                <div class="px-5 py-4 border-b border-slate-200 flex items-center justify-between bg-[#0B1B3F] text-white">
                    <div class="flex items-center gap-2.5">
                        <div class="w-8 h-8 rounded-lg bg-blue-600 flex items-center justify-center">
                            <x-ui.icon name="sparkles" class="w-4 h-4 text-white" />
                        </div>
                        <div>
                            <h2 class="text-sm font-bold leading-tight">Assistant DocPilot</h2>
                            <p class="text-[11px] text-slate-300 leading-tight">Contrôle documents, recherche &amp; chantier</p>
                        </div>
                    </div>
                    <div class="flex items-center gap-1">
                        @if ($messages !== [])
                            <button
                                type="button"
                                wire:click="clearConversation"
                                class="px-2 py-1 text-[11px] text-slate-300 hover:text-white rounded-lg hover:bg-white/10"
                            >
                                Effacer
                            </button>
                        @endif
                        <button
                            type="button"
                            wire:click="$set('open', false)"
                            aria-label="Fermer l'assistant"
                            class="p-1.5 rounded-lg text-slate-300 hover:text-white hover:bg-white/10"
                        >
                            <x-ui.icon name="x-mark" class="w-5 h-5" />
                        </button>
                    </div>
                </div>

                <div class="flex-1 overflow-y-auto p-4 space-y-3 bg-slate-50">
                    @if ($messages === [])
                        <div class="bg-white rounded-xl border border-slate-200 p-4 space-y-3 text-xs text-slate-600">
                            <p class="font-semibold text-slate-900">Comment puis-je vous aider ?</p>
                            <p class="text-[11px] text-slate-500">
                                Mes vérifications sont des indicateurs internes à partir de vos données DocPilot.
                            </p>
                            <div class="flex flex-wrap gap-2 pt-1">
                                @if ($contextDocumentId)
                                    <button
                                        type="button"
                                        wire:click="sendQuickPrompt('Vérifie ce document.')"
                                        class="px-2.5 py-1.5 rounded-lg bg-blue-50 hover:bg-blue-100 text-blue-700 font-medium text-[11px] border border-blue-200 text-left"
                                    >
                                        Vérifier ce document
                                    </button>
                                @endif
                                <button
                                    type="button"
                                    wire:click="sendQuickPrompt('Est-ce que ÉlecPro Services peut intervenir lundi ?')"
                                    class="px-2.5 py-1.5 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 font-medium text-[11px] text-left"
                                >
                                    ÉlecPro peut-il intervenir lundi ?
                                </button>
                                <button
                                    type="button"
                                    wire:click="sendQuickPrompt('Montre les sous-traitants à Lyon')"
                                    class="px-2.5 py-1.5 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 font-medium text-[11px] text-left"
                                >
                                    Sous-traitants à Lyon
                                </button>
                            </div>
                        </div>
                    @endif

                    @foreach ($messages as $mIdx => $msg)
                        <div class="flex {{ $msg['role'] === 'user' ? 'justify-end' : 'justify-start' }}">
                            <div class="max-w-[90%] rounded-2xl px-3.5 py-2.5 text-xs leading-relaxed shadow-2xs {{ $msg['role'] === 'user' ? 'bg-blue-600 text-white' : 'bg-white text-slate-800 border border-slate-200' }}">
                                <div class="whitespace-pre-line">{{ $msg['text'] }}</div>

                                @if (! empty($msg['actions']))
                                    <div class="flex flex-wrap gap-1.5 mt-2.5 pt-2 border-t border-slate-100">
                                        @foreach ($msg['actions'] as $aIdx => $act)
                                            @if ($act['type'] !== 'open' && ! $canMutate)
                                                @continue
                                            @endif
                                            @php
                                                $btnClass = match ($act['type']) {
                                                    'reject' => 'bg-rose-50 hover:bg-rose-100 text-rose-700 border-rose-200',
                                                    'reminder' => 'bg-amber-50 hover:bg-amber-100 text-amber-800 border-amber-200',
                                                    default => 'bg-blue-50 hover:bg-blue-100 text-blue-700 border-blue-200',
                                                };
                                            @endphp
                                            <button
                                                type="button"
                                                wire:click="executeAction({{ $mIdx }}, {{ $aIdx }})"
                                                class="px-2.5 py-1 rounded-lg border text-[11px] font-semibold transition-colors cursor-pointer {{ $btnClass }}"
                                            >
                                                {{ $act['label'] }}
                                            </button>
                                        @endforeach
                                    </div>
                                @endif
                            </div>
                        </div>
                    @endforeach

                    <div wire:loading wire:target="sendMessage,sendQuickPrompt" class="text-xs text-slate-500 italic px-1">
                        Analyse en cours...
                    </div>
                </div>

                <form wire:submit="sendMessage" class="p-3 border-t border-slate-200 bg-white">
                    <div class="flex items-center gap-2">
                        <input
                            type="text"
                            wire:model="input"
                            placeholder="Ex. Est-ce que ÉlecPro peut intervenir lundi ?"
                            aria-label="Message pour l'assistant"
                            class="flex-1 px-3 py-2 text-xs rounded-xl border border-slate-300 focus:outline-none focus:ring-2 focus:ring-blue-500/20 focus:border-blue-600"
                        />
                        <button
                            type="submit"
                            wire:loading.attr="disabled"
                            class="px-3.5 py-2 rounded-xl bg-blue-600 hover:bg-blue-700 text-white text-xs font-semibold disabled:opacity-50"
                        >
                            Envoyer
                        </button>
                    </div>
                    @error('input')
                        <p class="mt-1 text-[11px] text-rose-600">{{ $message }}</p>
                    @enderror
                </form>
            </aside>
        </div>
    @endif
</div>
