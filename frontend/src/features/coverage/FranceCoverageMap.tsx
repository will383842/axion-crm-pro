import { useEffect, useMemo, useRef, useState } from 'react';
import { Map as MlMap, setWorkerUrl, type ExpressionSpecification, type GeoJSONSource, type StyleSpecification } from 'maplibre-gl';
import 'maplibre-gl/dist/maplibre-gl.css';
import workerUrl from 'maplibre-gl/dist/maplibre-gl-worker.mjs?worker&url';
import { appliquerTotaux, SOURCE_DEPARTEMENTS } from './colorationCarte';
import { echelleRelative, expressionCouleur } from './echelleCarte';

/** maplibre-gl 6 sous Vite : le worker doit être déclaré, sinon il n'est pas livré. */
setWorkerUrl(workerUrl);

/** Type des données d'une source GeoJSON (le namespace global GeoJSON n'est plus exposé par maplibre-gl 6). */
type DonneesGeoJSON = Parameters<GeoJSONSource['setData']>[0];

/** L'entrée de l'échelle : le total posé par `appliquerTotaux`, 0 à défaut. */
const TOTAL_DEPARTEMENT = ['coalesce', ['feature-state', 'total'], 0];

/**
 * G42-011 — en deçà de ce déplacement (pixels écran), l'infobulle de survol
 * n'est pas repositionnée : l'œil ne verrait pas la différence, et chaque
 * repositionnement coûte un rendu React complet. Six pixels ≈ la moitié de
 * l'écart entre le curseur et l'infobulle (`hover.x + 14`).
 */
const SEUIL_DEPLACEMENT_PX = 6;

interface Cell {
  code: string;
  name: string;
  total: number;
  complete?: number;
  partial?: number;
  lat?: number;
  lon?: number;
}

// Sprint 18.9c — on FORCE MINIMAL_STYLE et on ignore VITE_MAPLIBRE_TILES_URL.
// Raison : openfreemap charge un sprite externe qui plante en AbortError au
// remount de FranceCoverageMap (TanStack Router preload double-mount), et
// le tileset externe ajoute ~5 MB + dépend de CSP. Pour MVP V1, fond blanc OK.
// À réactiver quand on aura : (a) MapLibre upgrade qui gère mieux abort sprite,
//                              (b) auto-hosted tileserver, (c) CSP autorisée.
const FORCE_MINIMAL = true;
const TILES_URL = FORCE_MINIMAL ? undefined : import.meta.env['VITE_MAPLIBRE_TILES_URL'];

// Style minimal sans tileset externe : fond blanc + nos polygones GeoJSON.
// Fond blanc (pas gris) pour que les départements gris clair soient bien visibles.
const MINIMAL_STYLE: StyleSpecification = {
  version: 8,
  sources: {},
  layers: [
    {
      id: 'background',
      type: 'background',
      paint: { 'background-color': '#ffffff' },
    },
  ],
};

// G42-011 — mesure du 2026-08-22 : 26 appels `LOG(` dans ce fichier, tous
// actifs EN PRODUCTION. Le diagnostic du Sprint 18.9c (dimensions du canvas,
// bornes du viewport, `innerHTML.slice(0, 200)` du conteneur, propriétés du
// premier département…) partait dans la console de l'utilisateur à chaque
// ouverture de `/coverage`. Deux coûts, pas un seul : le temps passé à
// sérialiser des objets MapLibre que personne ne lit, et ce que ces lignes
// racontent de l'intérieur de l'application à qui ouvre la console.
//
// Le diagnostic n'est pas perdu : il reste ENTIER en développement, où il a
// été écrit pour servir. En production, `LOG` est un no-op — on garde la
// fonction plutôt que de retirer les 26 appels, pour que le prochain qui
// ouvre ce fichier en `pnpm dev` retrouve exactement la trace de Sprint 18.9c.
const LOG: (...args: unknown[]) => void = import.meta.env.DEV
  ? (...args) => console.log('[FranceMap]', ...args)
  : () => {};

export function FranceCoverageMap({
  cells,
  onZoneClick,
}: {
  cells: Cell[];
  onZoneClick?: (code: string) => void;
}) {
  const containerRef = useRef<HTMLDivElement | null>(null);
  const mapRef = useRef<MlMap | null>(null);
  const onZoneClickRef = useRef(onZoneClick);
  const cellsRef = useRef(cells);
  // Codes colorés au dernier passage : ceux qui disparaissent repassent à 0.
  const codesColores = useRef<Set<string>>(new Set());
  // Échelle RELATIVE aux volumes affichés (2026-10-02) : avec des seuils fixes
  // à 2 000, tous les départements (des milliers à 615 507) avaient la même
  // teinte foncée.
  const echelle = useMemo(() => echelleRelative(cells.map((c) => c.total)), [cells]);
  const echelleRef = useRef(echelle);
  const [error, setError] = useState<string | null>(null);
  const [hover, setHover] = useState<{ code: string; name: string; total: number; x: number; y: number } | null>(null);
  useEffect(() => {
    cellsRef.current = cells;
  }, [cells]);
  useEffect(() => {
    onZoneClickRef.current = onZoneClick;
  }, [onZoneClick]);

  useEffect(() => {
    LOG('useEffect:init — container=', containerRef.current, 'cells.length=', cells.length);
    LOG('env VITE_STRICT_MODE=', import.meta.env['VITE_STRICT_MODE'], 'VITE_MAPLIBRE_TILES_URL=', TILES_URL);
    if (!containerRef.current) {
      LOG('useEffect:abort — no container ref');
      return;
    }
    const container = containerRef.current;
    const rect = container.getBoundingClientRect();
    const cs = window.getComputedStyle(container);
    LOG('container dims — w=', rect.width, 'h=', rect.height, 'display=', cs.display, 'visibility=', cs.visibility, 'position=', cs.position);
    if (rect.width === 0 || rect.height === 0) {
      LOG('⚠️ container has zero dimensions — map will not render');
    }
    let cancelled = false;
    LOG('creating maplibregl.Map…');

    const map = new MlMap({
      container,
      style: TILES_URL ?? MINIMAL_STYLE,
      center: [2.4, 46.6], // centre métropole
      zoom: 5,
      attributionControl: { compact: true },
    });
    mapRef.current = map;
    LOG('map instance created');

    map.on('styledata', () => LOG('event:styledata — isStyleLoaded=', map.isStyleLoaded()));
    map.on('sourcedata', (e) => {
      const dataType = (e as { dataType?: string }).dataType;
      const sourceId = (e as { sourceId?: string }).sourceId;
      const isSourceLoaded = (e as { isSourceLoaded?: boolean }).isSourceLoaded;
      if (sourceId === 'departements') {
        LOG('event:sourcedata — dataType=', dataType, 'sourceId=', sourceId, 'isSourceLoaded=', isSourceLoaded);
      }
    });
    map.on('dataloading', (e) => {
      const sourceId = (e as { sourceId?: string }).sourceId;
      LOG('event:dataloading — sourceId=', sourceId);
    });
    let idleLogged = false;
    map.on('idle', () => {
      if (idleLogged) return;
      idleLogged = true;
      const canvas = map.getCanvas();
      const cContainer = map.getContainer();
      const cCanvas = window.getComputedStyle(canvas);
      const bounds = map.getBounds();
      LOG('event:idle — map fully rendered');
      LOG('canvas buffer dims — width=', canvas.width, 'height=', canvas.height);
      LOG('canvas CSS dims — clientW=', canvas.clientWidth, 'clientH=', canvas.clientHeight, 'display=', cCanvas.display, 'position=', cCanvas.position);
      LOG('canvas style.cssText=', canvas.style.cssText);
      LOG('mapcontainer children=', cContainer.children.length, 'innerHTML start=', cContainer.innerHTML.slice(0, 200));
      LOG('viewport bounds — sw=', bounds.getSouthWest().toArray(), 'ne=', bounds.getNorthEast().toArray(), 'center=', map.getCenter().toArray(), 'zoom=', map.getZoom());

      // Inspecte le 1er feature pour vérifier WGS84 (lon ∈ [-5,10], lat ∈ [41,52] pour FR métropole).
      try {
        const features = map.querySourceFeatures('departements');
        if (features.length > 0) {
          const first = features[0]!;
          const geom = first.geometry as { type?: string; coordinates?: unknown };
          // Premier point du premier ring si Polygon, sinon de la 1re polygon du MultiPolygon.
          let firstCoord: unknown = null;
          if (geom.type === 'Polygon') {
            firstCoord = (geom.coordinates as number[][][])[0]?.[0];
          } else if (geom.type === 'MultiPolygon') {
            firstCoord = (geom.coordinates as number[][][][])[0]?.[0]?.[0];
          }
          LOG('first feature — geom.type=', geom.type, 'firstCoord=', firstCoord, 'properties=', first.properties);

          // Auto-fitBounds sur les features (si elles existent et ont l'air valides WGS84).
          if (Array.isArray(firstCoord) && firstCoord.length === 2) {
            const [lon, lat] = firstCoord as [number, number];
            const isWGS84 = lon > -180 && lon < 180 && lat > -90 && lat < 90;
            LOG('WGS84 check —', isWGS84 ? '✅ OK' : '⚠️ NOT WGS84 — projection probable Lambert93 ou autre');
            if (isWGS84) {
              LOG('forcing fitBounds [[-5, 41], [10, 52]] (France métropole)');
              map.fitBounds([[-5, 41], [10, 52]], { padding: 20, animate: false });
              map.resize();
            }
          }
        } else {
          LOG('⚠️ no features in source departements at idle!');
        }
      } catch (err) {
        LOG('⚠️ querySourceFeatures failed', err);
      }
    });

    map.on('load', () => {
      LOG('event:load — cancelled=', cancelled);
      if (cancelled) return;

      // GeoJSON source des départements.
      // Sprint 18.9c — servi localement via /tiles/admin/departements.geojson
      // (téléchargé via setup script — pas commité au repo pour ne pas alourdir).
      // Surcharge possible via VITE_DEPARTEMENTS_GEOJSON_URL.
      const geojsonUrl = import.meta.env['VITE_DEPARTEMENTS_GEOJSON_URL']
        ?? '/tiles/admin/departements.geojson';
      LOG('adding source — url=', geojsonUrl);

      // G42-003 — RETIRÉ le 2026-08-20 : un `fetch(geojsonUrl)` de diagnostic
      // tournait ici EN PLUS de l'`addSource` ci-dessous. Il téléchargeait le
      // fichier ENTIER (1 079 714 o, chiffre de l'audit), en lisait le corps
      // (`await r.text()`), le parsait (`JSON.parse`)… pour écrire quatre
      // lignes dans la console. Soit 2 159 428 o par ouverture de `/coverage`
      // au lieu de 1 079 714 o, dont la moitié jetée sans rien afficher.
      //
      // ⚠️ Ce n'était pas seulement du gaspillage : c'est CE fetch-là que
      // `src/main.tsx:47` accuse d'« AbortError sur fetch geojson » au
      // double-montage, et pour lequel `StrictMode` a été désactivé sur toute
      // l'application. `map.addSource` gère son propre abandon.
      //
      // Ce qu'on perd : le diagnostic 404/CSP/CORS hors-map. Il n'est pas
      // perdu — `map.on('error')` (plus bas) reçoit déjà l'erreur de source,
      // avec `status` et `url`, et l'affiche à l'utilisateur.

      // `promoteId: 'code'` (2026-10-02) : l'identifiant d'un département EST
      // son code (« 01 », « 2A », « 971 »), le même que celui des cellules de
      // l'API. On le colore donc directement, sans balayer la source — c'est
      // ce balayage qui laissait toute la carte grise en production.
      // Démo (DM1-DIV) : le fond de carte vient du faux serveur local, lu ici dans
      // la page (le faux serveur ne voit pas les requêtes d'un worker). Jamais une
      // tuile ni un service extérieur. Hors démo, `VITE_DEMO` est figé à vide au
      // build : ce bloc disparaît et la source reste l'adresse ci-dessus.
      const enDemo = import.meta.env.VITE_DEMO === '1';
      map.addSource('departements', {
        type: 'geojson',
        data: enDemo ? { type: 'FeatureCollection', features: [] } : geojsonUrl,
        promoteId: 'code',
      });
      if (enDemo) {
        void fetch(String(geojsonUrl))
          .then((r) => r.json() as Promise<DonneesGeoJSON>)
          .then((fond) => {
            if (cancelled) return;
            const source = map.getSource('departements') as unknown as { setData?: (donnees: DonneesGeoJSON) => void } | undefined;
            source?.setData?.(fond);
          })
          .catch(() => undefined);
      }

      // Les cellules arrivent souvent AVANT la fin du chargement du GeoJSON :
      // on colore dès que la source est prête, avec les cellules les plus
      // récentes. Une seule fois — ensuite, l'effet sur `cells` prend le relais.
      let sourcePrete = false;
      map.on('sourcedata', (e) => {
        if (sourcePrete || cancelled) return;
        if ((e as { sourceId?: string }).sourceId !== SOURCE_DEPARTEMENTS) return;
        if (!map.isSourceLoaded(SOURCE_DEPARTEMENTS)) return;
        const colores = appliquerTotaux(map, cellsRef.current, codesColores.current);
        if (colores !== null) {
          sourcePrete = true;
          codesColores.current = colores;
        }
      });

      // Halo de fond doux derrière les départements (effet "carte premium")
      map.addLayer({
        id: 'dept-shadow',
        type: 'fill',
        source: 'departements',
        paint: { 'fill-color': '#0f172a', 'fill-opacity': 0.04, 'fill-translate': [0, 4] },
      });

      map.addLayer({
        id: 'dept-fill',
        type: 'fill',
        source: 'departements',
        paint: {
          // Gris clair (distinct du fond blanc) pour 0, puis les classes de
          // l'échelle relative ; mis à jour quand les cellules changent.
          'fill-color': expressionCouleur(echelleRef.current, TOTAL_DEPARTEMENT) as never,
          'fill-opacity': [
            'case',
            ['boolean', ['feature-state', 'hover'], false], 1,
            0.88,
          ],
        },
      });

      map.addLayer({
        id: 'dept-outline',
        type: 'line',
        source: 'departements',
        paint: {
          'line-color': [
            'case',
            ['boolean', ['feature-state', 'hover'], false], '#0f172a',
            '#94a3b8',
          ],
          'line-width': [
            'case',
            ['boolean', ['feature-state', 'hover'], false], 2.5,
            0.8,
          ],
        },
      });
      LOG('layers added — dept-shadow + dept-fill + dept-outline');

      map.on('click', 'dept-fill', (e) => {
        const code = e.features?.[0]?.properties?.['code'] as string | undefined;
        const cb = onZoneClickRef.current;
        if (code && cb) cb(code);
      });
      let hoveredId: string | number | null = null;
      // G42-011 — dernier état RÉELLEMENT poussé dans React, pour ne pas le
      // repousser à l'identique (cf. le `mousemove` plus bas).
      let dernierSurvol: { code: string; x: number; y: number } | null = null;
      const clearHoverState = () => {
        if (hoveredId !== null) {
          map.setFeatureState({ source: 'departements', id: hoveredId }, { hover: false });
          hoveredId = null;
        }
      };
      map.on('mouseenter', 'dept-fill', () => (map.getCanvas().style.cursor = 'pointer'));
      map.on('mouseleave', 'dept-fill', () => {
        map.getCanvas().style.cursor = '';
        clearHoverState();
        dernierSurvol = null;
        setHover(null);
      });
      map.on('mousemove', 'dept-fill', (e) => {
        const f = e.features?.[0];
        if (!f) return;
        if (f.id !== undefined && f.id !== hoveredId) {
          clearHoverState();
          hoveredId = f.id;
          map.setFeatureState({ source: 'departements', id: f.id }, { hover: true });
        }
        const props = f.properties ?? {};
        const code = (props['code'] as string | undefined) ?? '?';

        // 🔴 G42-011, mesuré le 2026-08-22 : `setHover` était appelé à CHAQUE
        // événement de souris. Le garde `f.id !== hoveredId` juste au-dessus ne
        // protège que le `setFeatureState` de MapLibre (peint hors React) ; le
        // `setState`, lui, passait toujours. Un déplacement lent sur un seul
        // département suffisait donc à déclencher des dizaines de rendus React
        // par seconde, chacun re-parcourant `cellsRef.current` pour retrouver
        // la même cellule et réafficher la même infobulle.
        //
        // On ne pousse plus que ce qui CHANGE quelque chose à l'écran : un
        // autre département, ou un déplacement visible. Le seuil est en pixels
        // écran et non en temps (pas de throttle) : l'infobulle suit le curseur
        // sans saccade perceptible, et s'arrête net quand le curseur s'arrête.
        if (
          dernierSurvol !== null &&
          dernierSurvol.code === code &&
          Math.abs(e.point.x - dernierSurvol.x) < SEUIL_DEPLACEMENT_PX &&
          Math.abs(e.point.y - dernierSurvol.y) < SEUIL_DEPLACEMENT_PX
        ) {
          return;
        }
        dernierSurvol = { code, x: e.point.x, y: e.point.y };

        const name = (props['nom'] as string | undefined) ?? (props['name'] as string | undefined) ?? code;
        const cell = cellsRef.current.find((c) => c.code === code);
        setHover({
          code,
          name,
          total: cell?.total ?? 0,
          x: e.point.x,
          y: e.point.y,
        });
      });
    });

    map.on('error', (e) => {
      const errObj = e?.error as { message?: string; status?: number; url?: string; stack?: string; name?: string } | undefined;
      const msg = errObj?.message ?? 'Erreur carte';
      LOG('⚠️ event:error — message=', msg, 'status=', errObj?.status, 'url=', errObj?.url, 'fullError=', e?.error);
      // AbortError lors d'un remount (TanStack Router preload, navigation rapide) est bénin :
      // la map est remplacée, l'ancienne fetch est annulée. Pas d'erreur utilisateur.
      const isBenignAbort =
        errObj?.name === 'AbortError' ||
        msg.includes('aborted') ||
        msg.includes('AbortError');
      // Le détail technique reste dans la console : à l'écran, une phrase en français.
      if (!cancelled && !isBenignAbort) setError('Le fond de carte n’a pas pu être chargé. Certaines zones peuvent manquer : rechargez la page.');
    });

    return () => {
      LOG('useEffect:cleanup — calling map.remove() (cancelled=', cancelled, ')');
      cancelled = true;
      map.remove();
      mapRef.current = null;
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  // Met à jour la coloration quand les cellules changent. Si la source n'est
  // pas encore chargée, `appliquerTotaux` ne fait rien et rend `null` : c'est
  // l'écouteur `sourcedata` (plus haut) qui colorera, avec `cellsRef`.
  useEffect(() => {
    const map = mapRef.current;
    if (!map) return;
    const colores = appliquerTotaux(map, cells, codesColores.current);
    if (colores !== null) codesColores.current = colores;
  }, [cells]);

  // Les seuils suivent les cellules : la couche, si elle existe déjà, reçoit
  // la nouvelle échelle ; sinon elle la lira à sa création (`echelleRef`).
  useEffect(() => {
    echelleRef.current = echelle;
    const map = mapRef.current;
    if (!map || !map.getLayer('dept-fill')) return;
    map.setPaintProperty('dept-fill', 'fill-color', expressionCouleur(echelle, TOTAL_DEPARTEMENT) as ExpressionSpecification);
  }, [echelle]);

  return (
    <div className="relative h-[640px] w-full overflow-hidden rounded-2xl bg-gradient-to-br from-slate-50 via-white to-sky-50/30">
      <div ref={containerRef} className="absolute inset-0" style={{ width: '100%', height: '100%' }} aria-label="Carte de couverture France" role="region" />

      {/* Légende flottante glassmorphism */}
      {/* D27-007 — `--shadow-popover` et non une valeur litterale : cette legende
          FLOTTE au-dessus de la carte, c'est l'intention que porte ce jeton.
          Mesure du 2026-08-22 : elle portait `0_8px_32px_-8px_rgb(0_0_0/0.12)`,
          une valeur qui ne correspondait a AUCUN des trois jetons d'ombre —
          personne ne l'avait decidee, elle avait simplement ete recopiee de
          travers. */}
      <div className="pointer-events-none absolute bottom-4 left-4 rounded-2xl bg-white/85 px-4 py-3 text-xs shadow-[var(--shadow-popover)] ring-1 ring-slate-200/60 backdrop-blur-md">
        <div className="mb-2 flex items-center gap-2">
          <span className="text-xs font-semibold uppercase tracking-wider text-slate-500">Entreprises</span>
        </div>
        {/* Une case par ligne : les libellés sont des intervalles
            (« 10 000 à 15 000 »), trop longs pour tenir côte à côte. */}
        <ul className="flex flex-col gap-1">
          {echelle.legende.map((i) => (
            <li key={i.libelle} className="flex items-center gap-2">
              <span className="block h-3 w-6 shrink-0 rounded-md ring-1 ring-slate-200/60" style={{ backgroundColor: i.couleur }} />
              <span className="whitespace-nowrap text-xs font-medium text-slate-600">{i.libelle}</span>
            </li>
          ))}
        </ul>
      </div>

      {/* Tooltip moderne ancré sur le curseur, avec offset intelligent */}
      {hover ? (
        <div
          className="pointer-events-none absolute z-10 rounded-xl bg-slate-900/95 px-3.5 py-2.5 text-xs text-white shadow-2xl shadow-slate-900/20 ring-1 ring-white/10 backdrop-blur-sm"
          style={{ left: Math.min(hover.x + 14, 900), top: Math.min(hover.y + 14, 540) }}
        >
          <div className="flex items-center gap-2">
            <span className="rounded-md bg-white/10 px-1.5 py-0.5 font-mono text-xs text-slate-200">{hover.code}</span>
            <span className="font-semibold tracking-tight">{hover.name}</span>
          </div>
          <div className="mt-1 text-xs text-slate-300">
            {hover.total > 0 ? (
              <>
                <span className="font-semibold text-white">{hover.total.toLocaleString('fr-FR')}</span> entreprises
              </>
            ) : (
              <span className="text-slate-400">Pas encore traité</span>
            )}
          </div>
        </div>
      ) : null}

      {error ? (
        <div role="alert" className="absolute bottom-4 right-4 rounded-xl bg-rose-50/95 px-3 py-2 text-xs font-medium text-rose-700 shadow-sm ring-1 ring-rose-200 backdrop-blur-sm">
          {error}
        </div>
      ) : null}
    </div>
  );
}
