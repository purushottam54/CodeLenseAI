"""
CodeLens AI — Base Import Resolver
"""
from abc import ABC, abstractmethod
from typing import Dict, Any, Optional


class BaseResolver(ABC):
    """
    Abstract base class for language-specific import resolvers.
    """

    @abstractmethod
    def resolve_import(
        self,
        import_row: Dict[str, Any],
        source_file: Dict[str, Any],
        file_index: Any,
    ) -> Dict[str, Any]:
        """
        Resolves an import row to:
        - an internal file in the project (target_file_id),
        - an external library package (target_external),
        - ignored (stdlib/built-in), or
        - unresolved.

        Returns a dictionary:
        {
            "target_file_id": Optional[int],
            "target_external": Optional[str],
            "is_resolved": bool,
            "is_ignored": bool,
        }
        """
        pass
