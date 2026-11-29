<x-app-layout>
    <x-slot name="header">
        <div>
            <p class="text-[10px] font-semibold uppercase tracking-[0.18em] text-eneam-700">Bibliothèque</p>
            <h1 class="text-base font-semibold text-slate-900">Anciens mémoires</h1>
            <p class="text-xs text-slate-500">Gérez les notices d’archives, ajoutez les documents et suivez leur vérification.</p>
        </div>
    </x-slot>

    <div class="space-y-5">
        <div class="flex flex-wrap items-center justify-between gap-4 rounded-2xl bg-white p-5 shadow-soft ring-1 ring-slate-200/70">
            <div>
                <p class="text-sm font-semibold text-slate-900">{{ $archives->total() }} notice{{ $archives->total() === 1 ? '' : 's' }} d’archive</p>
                <p class="mt-1 text-xs text-slate-500">{{ $aNumeriser }} document{{ $aNumeriser === 1 ? '' : 's' }} à numériser</p>
            </div>
            <a href="{{ route('archives.create') }}"
               class="inline-flex items-center gap-2 rounded-xl bg-eneam-800 px-4 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-eneam-900">
                <x-nav-icon name="upload" class="h-4 w-4" />
                Ajouter un ancien mémoire
            </a>
        </div>

        @if (session('success'))
            <div class="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
                {{ session('success') }}
            </div>
        @endif

        <section class="overflow-hidden rounded-2xl bg-white shadow-soft ring-1 ring-slate-200/70">
            @if ($archives->isEmpty())
                <div class="px-5 py-12 text-center">
                    <p class="text-sm font-semibold text-slate-700">Aucun ancien mémoire enregistré</p>
                    <p class="mt-1 text-xs text-slate-500">Ajoutez une notice pour commencer à constituer le fonds historique.</p>
                </div>
            @else
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-slate-100 text-sm">
                        <thead class="bg-slate-50 text-left text-xs uppercase tracking-wider text-slate-500">
                            <tr>
                                <th class="px-5 py-3 font-semibold">Titre / auteur</th>
                                <th class="px-5 py-3 font-semibold">Filière</th>
                                <th class="px-5 py-3 font-semibold">Année</th>
                                <th class="px-5 py-3 font-semibold">Document</th>
                                <th class="px-5 py-3 font-semibold">Statut</th>
                                <th class="px-5 py-3 text-right font-semibold">Action</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            @foreach ($archives as $memoire)
                                @php
                                    $aNumeriser = $memoire->fichier_pdf === null;
                                @endphp
                                <tr class="hover:bg-slate-50/70">
                                    <td class="max-w-sm px-5 py-3">
                                        <p class="truncate font-medium text-slate-800">{{ $memoire->titre }}</p>
                                        <p class="mt-0.5 truncate text-xs text-slate-500">{{ $memoire->auteur_nom ?? 'Auteur non renseigné' }}</p>
                                    </td>
                                    <td class="px-5 py-3 text-slate-600">{{ $memoire->filiere?->code ?? '—' }}</td>
                                    <td class="px-5 py-3 text-slate-600">{{ $memoire->annee?->libelle ?? '—' }}</td>
                                    <td class="px-5 py-3">
                                        <span class="text-xs font-medium {{ $aNumeriser ? 'text-amber-700' : 'text-emerald-700' }}">
                                            {{ $aNumeriser ? 'À numériser' : 'PDF joint' }}
                                        </span>
                                    </td>
                                    <td class="px-5 py-3">
                                        <x-status-badge :statut="$aNumeriser ? 'a_numeriser' : $memoire->statut" />
                                    </td>
                                    <td class="whitespace-nowrap px-5 py-3 text-right">
                                        @if ($aNumeriser)
                                            <a href="{{ route('archives.edit', $memoire) }}" class="font-semibold text-eneam-700 hover:text-eneam-900">
                                                Joindre le PDF
                                            </a>
                                        @else
                                            <a href="{{ route('catalogue.show', $memoire) }}" class="font-semibold text-eneam-700 hover:text-eneam-900">
                                                Ouvrir la notice
                                            </a>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <div class="border-t border-slate-100 px-5 py-4">{{ $archives->links() }}</div>
            @endif
        </section>
    </div>
</x-app-layout>
