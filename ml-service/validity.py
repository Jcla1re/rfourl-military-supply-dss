"""Cluster-validity scores for the K-Means model (read-only: nothing here is used to classify an item).

Same features, scaling and K-Means settings as /cluster (log1p, MinMaxScaler, n_init=10, random_state=42). For each K
it reports the silhouette, Davies-Bouldin and Calinski-Harabasz scores, and how stable the clusters are when K-Means
is started from other random seeds (adjusted Rand index against the seed-42 clustering).
"""

import numpy as np
from sklearn.cluster import KMeans
from sklearn.metrics import (
    adjusted_rand_score,
    calinski_harabasz_score,
    davies_bouldin_score,
    silhouette_score,
)

from config import FEATURES, N_INIT, RANDOM_STATE
from preprocessing import normalize_features, to_feature_frame

K_RANGE = range(2, 7)
STABILITY_SEEDS = list(range(1, 11))


def validity_scores(items: list[dict], k_values=K_RANGE, seeds=STABILITY_SEEDS) -> dict:
    frame = to_feature_frame(items)
    X, _ = normalize_features(frame)
    distinct = int(len(np.unique(X, axis=0)))

    scores = []
    for k in k_values:
        if distinct <= k:
            scores.append({"k": k, "silhouette": None, "davies_bouldin": None, "calinski_harabasz": None,
                           "ari_mean": None, "ari_min": None, "sizes": []})
            continue
        labels = KMeans(n_clusters=k, random_state=RANDOM_STATE, n_init=N_INIT).fit_predict(X)
        aris = [
            adjusted_rand_score(labels, KMeans(n_clusters=k, random_state=s, n_init=N_INIT).fit_predict(X))
            for s in seeds
        ]
        scores.append({
            "k": k,
            "silhouette": float(silhouette_score(X, labels)),
            "davies_bouldin": float(davies_bouldin_score(X, labels)),
            "calinski_harabasz": float(calinski_harabasz_score(X, labels)),
            "ari_mean": float(np.mean(aris)),
            "ari_min": float(np.min(aris)),
            "sizes": sorted((int(n) for n in np.bincount(labels)), reverse=True),
        })

    zero = int((frame[FEATURES[0]] <= 0).sum())
    return {"scores": scores, "n_items": int(len(frame)), "distinct_points": distinct,
            "zero_demand_items": zero, "stability_seeds": len(seeds)}
