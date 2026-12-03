---
paths:
  - 'app/Models/**'
---

# Models

## Query-shape rules are single-sourced — never re-implement inline
scopeVisibleTo (connection-aware visibility) lives ONLY in App\Models\Concerns\VisibleToScope; the geohash TILE bbox ONLY in Geohash::applyBounds / Geohash::applyNeighbourhood and the RADIUS bbox ONLY in ProximityQuery::applyBoundingBox (all take the coordinate columns as parameters) — no inline whereBetween on a lat/lng column anywhere else; slug transliteration ONLY in SlugService; share-token hash_equals ONLY in HasShareToken. Compose the scopes/traits/helpers — never re-implement the clause. Enforced by composer invariants (scripts/check_platform_invariants.sh, INV-1..5, INV-19) and CI.
