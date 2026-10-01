import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent.parent))

import pytest

from stub import StubApi


@pytest.fixture
def stub():
    api = StubApi().start()
    yield api
    api.stop()
