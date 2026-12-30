from lifedash.tool_scopes import scope_for_path


def test_house_tool_settings_need_homeassistant_scopes():
    assert scope_for_path("/api/v1/settings/tool/house", False) == "homeassistant:read"
    assert scope_for_path("/api/v1/settings/tool/house", True) == "homeassistant:write"
