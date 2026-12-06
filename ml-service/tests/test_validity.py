import os
import sys

import pytest

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))

from app import app  # noqa: E402


@pytest.fixture
def client():
    app.config["TESTING"] = True
    with app.test_client() as c:
        yield c


def three_groups():
    items = []
    for g, (avg, std) in enumerate([(10, 3), (1, 0.8), (0.05, 0.2)]):
        for i in range(8):
            items.append({"item_id": f"G{g}-{i}", "unit_cost": 100, "lead_time_days": 7,
                          "avg_daily_demand": avg * (1 + i * 0.02), "demand_std_dev": std * (1 + i * 0.02)})
    return items


def test_scores_for_k2_to_k6(client):
    res = client.post("/validity", json={"items": three_groups()})
    assert res.status_code == 200
    body = res.get_json()
    assert [s["k"] for s in body["scores"]] == [2, 3, 4, 5, 6]
    k3 = body["scores"][1]
    assert k3["silhouette"] > 0.8
    assert k3["ari_mean"] == pytest.approx(1.0)
    assert k3["sizes"] == [8, 8, 8]
    assert body["n_items"] == 24


def test_it_classifies_nothing_and_does_not_change_cluster(client):
    items = three_groups()
    before = client.post("/cluster", json={"items": items, "n_clusters": 3}).get_json()
    client.post("/validity", json={"items": items})
    assert client.post("/cluster", json={"items": items, "n_clusters": 3}).get_json() == before


def test_bad_requests(client):
    assert client.post("/validity", json={"items": []}).status_code == 400
    assert client.post("/validity", json={"items": [{"item_id": "x"}] * 8}).status_code == 400
    assert client.post("/validity", json={"items": three_groups()[:5]}).status_code == 400
