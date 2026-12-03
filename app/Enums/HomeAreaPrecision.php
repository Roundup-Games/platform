<?php

namespace App\Enums;

/**
 * How precisely a member's home area is placed (D352).
 *
 * Hub is the default: the member belongs to a city hub and the stored
 * coordinates are the hub's centroid. Neighborhood is the optional
 * refinement: one geohash-5 cell (about 3.0 × 2.4 km at Berlin's latitude)
 * whose centre is stored instead. There is no finer level — a raw device
 * fix is snapped to a cell and discarded.
 */
enum HomeAreaPrecision: string
{
    case Hub = 'hub';

    case Neighborhood = 'neighborhood';
}
