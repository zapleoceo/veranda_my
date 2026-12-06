import contextlib
import datetime as dt
import json
import sqlite3
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch

import afisha
from test_reviewed_torrent import API, FILM, MAG, RECORD, Time, page

SEARCH = "https://distribution.example/search"
HOSTS = {"distribution.example"}
RELEASE = dict(RECORD, russian_dub=True, embedded_ads=False, resolution=1080)


class SearchTest(unittest.TestCase):
    def test_new_afisha_reaches_station_once_without_a_preloaded_release(self):
        calls = []
        uploads = []
        tasks = []

        def catalog(url, body):
            calls.append((url, body))
            return json.dumps({"releases": [
                dict(RELEASE, embedded_ads=True), dict(RELEASE, russian_dub=False),
                dict(RELEASE, bytes=4_000_000_001), dict(RELEASE, year=2025),
                dict(RELEASE, resolution=720), RELEASE,
            ]}).encode()

        class Station:
            user = "fixture"

            def tasks(self):
                return tasks

            def create(self, uri, dest):
                uploads.append(uri)
                tasks.append(dict(id="dbid_1", username=self.user, type="bt",
                                  additional={"detail": {"destination": dest, "uri": uri}}))

        now = Time.now(afisha.TZ)
        shows, unparsed = afisha.schedule(page(), now)
        self.assertEqual(unparsed, 0)
        search = afisha.CatalogSearch(dict(search_url=SEARCH, allowed_hosts=list(HOSTS)), catalog)
        with (tempfile.TemporaryDirectory() as d,
              contextlib.closing(sqlite3.connect(":memory:")) as db,
              patch.object(afisha, "fetch", return_value=json.dumps({"magnet": MAG}).encode()) as resolve):
            root = Path(d)
            def tick(current, *, enabled=True):
                return afisha.tick(db, current, shows, [], HOSTS, root, "Download/Afisha",
                                   [root], Station(), torrent_enabled=enabled, catalog_search=search)
            self.assertEqual(tick(now, enabled=False), [("no-approved-source", FILM)])
            self.assertEqual(calls, [])
            self.assertIn(("verified-task", FILM), tick(now))
            self.assertEqual(tick(now + dt.timedelta(minutes=1)), [])
            resolve.assert_called_once_with(API)
        self.assertEqual(calls, [(SEARCH, {"title": "тест", "year": "2026", "language": "ru"})])
        self.assertEqual(uploads, [MAG])

    def test_unknown_or_ambiguous_result_is_not_resolved(self):
        for rows in ([RELEASE, RELEASE], [{"title": "Тест"}], [{"year": 2026}], []):
            search = afisha.CatalogSearch(dict(search_url=SEARCH, allowed_hosts=list(HOSTS)),
                                          lambda u, b: json.dumps({"releases": rows}).encode())
            with patch.object(afisha, "fetch") as resolve:
                self.assertIsNone(search.find(FILM, HOSTS))
                resolve.assert_not_called()

    def test_unapproved_search_origin_is_rejected_before_network(self):
        for url in ("https://unapproved.example/search", SEARCH + "?password=x"):
            with self.assertRaises(ValueError):
                afisha.CatalogSearch(dict(search_url=url, allowed_hosts=list(HOSTS)), None)
