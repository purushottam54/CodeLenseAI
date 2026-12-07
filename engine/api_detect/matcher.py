"""
CodeLens AI — API Consumer to Endpoint Matcher
"""
import re
from urllib.parse import urlparse
from typing import List, Dict, Any, Optional, Tuple


class ApiMatcher:
    """Matches frontend consumer HTTP calls against discovered project endpoints."""

    def __init__(self, endpoints: List[Dict[str, Any]], file_map: Optional[Dict[int, str]] = None):
        """
        endpoints: list of endpoint dicts with id, normalized_path, http_method, path, framework, etc.
        file_map: optional mapping from file_id to relative file path
        """
        self.endpoints = endpoints
        self.file_map = file_map or {}

    def match_consumers(self, consumers: List[Dict[str, Any]]) -> List[Dict[str, Any]]:
        """
        Match each consumer to an endpoint.
        Returns the updated consumer list with endpoint_id and match_status.
        """
        for consumer in consumers:
            raw_url = consumer.get("raw_url", "")
            method = (consumer.get("http_method") or "GET").upper()
            caller_file_id = consumer.get("file_id", 0)
            caller_file_path = self.file_map.get(caller_file_id, "")

            # 1. Check dynamic or empty
            if not raw_url or raw_url == "<dynamic>":
                consumer["match_status"] = "unmatched"
                consumer["endpoint_id"] = None
                continue

            # 2. Check external absolute URLs
            if self._is_external_url(raw_url):
                consumer["match_status"] = "unmatched"
                consumer["endpoint_id"] = None
                continue

            # 3. Clean consumer path
            clean_path = self._clean_consumer_url(raw_url, caller_file_path)

            # 4. Find matching endpoints
            matches = self._find_matching_endpoints(clean_path, method, caller_file_path)

            if len(matches) == 1:
                consumer["match_status"] = "matched"
                consumer["endpoint_id"] = matches[0].get("id")
            else:
                # Ambiguous tie (>1) or no match (0)
                consumer["match_status"] = "unmatched"
                consumer["endpoint_id"] = None

        return consumers

    def _is_external_url(self, raw_url: str) -> bool:
        """Check if URL points to an external remote domain."""
        if raw_url.startswith("http://") or raw_url.startswith("https://"):
            try:
                parsed = urlparse(raw_url)
                netloc = parsed.netloc.lower().split(":")[0]
                if netloc not in ("localhost", "127.0.0.1", ""):
                    return True
            except Exception:
                pass
        return False

    def _clean_consumer_url(self, raw_url: str, caller_file_path: str) -> str:
        """Strip origin, query string, hash, and normalize path."""
        u = raw_url
        if u.startswith("http://") or u.startswith("https://"):
            try:
                parsed = urlparse(u)
                u = parsed.path
            except Exception:
                pass

        # Strip query string and hash
        u = u.split("?")[0].split("#")[0]

        # Resolve relative path if starts with ./ or ../
        if u.startswith("./") or u.startswith("../"):
            caller_dir = "/".join(caller_file_path.split("/")[:-1])
            combined = caller_dir + "/" + u
            parts = []
            for part in combined.split("/"):
                if part in ("", "."):
                    continue
                elif part == "..":
                    if parts:
                        parts.pop()
                else:
                    parts.append(part)
            u = "/" + "/".join(parts)

        if not u.startswith("/"):
            u = "/" + u

        # Collapse multiple slashes
        u = re.sub(r"/+", "/", u)

        # Strip trailing slash if > 1 char
        if len(u) > 1 and u.endswith("/"):
            u = u[:-1]

        return u

    def _find_matching_endpoints(
        self,
        clean_path: str,
        method: str,
        caller_file_path: str
    ) -> List[Dict[str, Any]]:
        """Find endpoints that match method and path."""
        consumer_segments = [s for s in clean_path.strip("/").split("/") if s]
        candidates = []

        for ep in self.endpoints:
            # Method check
            ep_method = ep.get("http_method", "GET").upper()
            if ep_method != "ANY" and ep_method != method:
                continue

            ep_norm = ep.get("normalized_path", "")
            ep_raw = ep.get("path", "")

            # Exact path match
            if ep_norm == clean_path or ep_raw == clean_path:
                candidates.append((10, ep))
                continue

            # Compare relative file path for file-based endpoints
            # e.g., consumer calls '/api/tasks.php' or endpoint is '/api/tasks.php'
            if ep.get("framework") == "plain_php":
                ep_file = ep_norm.lstrip("/")
                consumer_file = clean_path.lstrip("/")
                if ep_file.endswith(consumer_file) or consumer_file.endswith(ep_file):
                    candidates.append((9, ep))
                    continue

            # Segment by segment matching
            ep_segments = [s for s in ep_norm.strip("/").split("/") if s]
            if len(consumer_segments) == len(ep_segments):
                match = True
                score = 5
                for c_seg, e_seg in zip(consumer_segments, ep_segments):
                    if c_seg == e_seg:
                        score += 1
                    elif (e_seg.startswith("{") and e_seg.endswith("}")) or c_seg == "{param}":
                        score += 0.5
                    else:
                        match = False
                        break

                if match:
                    candidates.append((score, ep))

        if not candidates:
            return []

        # Sort by match score descending
        candidates.sort(key=lambda x: x[0], reverse=True)
        top_score = candidates[0][0]
        top_matches = [ep for score, ep in candidates if score == top_score]

        return top_matches
