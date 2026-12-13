from packing_agent.clock import Clock, sample_offset


def test_offset_uses_round_trip_midpoint():
    # sent at 1000, answered at 1100 (PC clock); ERP said 950 at the midpoint 1050 → PC is 100 ms ahead
    assert sample_offset(1000, 1100, 950) == (100, 100)


def test_best_sample_is_the_shortest_round_trip():
    c = Clock()
    c.observe(0, 2000, 0)        # rtt 2000 → offset 1000 (noisy)
    c.observe(10_000, 10_040, 9_920)  # rtt 40 → offset 100
    c.observe(20_000, 20_900, 19_000)  # rtt 900 → offset 1450
    assert c.offset_ms == 100
    assert c.to_local(5_000) == 5_100
    assert c.to_server(5_100) == 5_000


def test_unknown_clock_is_zero_and_not_known():
    c = Clock()
    assert not c.known and c.offset_ms == 0
