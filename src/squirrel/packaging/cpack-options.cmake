# ------------------------------------------------------------------------------
# Per-generator CPack settings (CPACK_PROJECT_CONFIG_FILE, see windows.cmake).
# cpack reads this once for each generator it runs, with CPACK_GENERATOR set to
# that one generator, so the .msi and the portable .zip can differ here.
# ------------------------------------------------------------------------------

if(CPACK_GENERATOR STREQUAL "ZIP")
    # squirrel_<version>_Windows-x64-portable.zip, unpacking to a folder of the
    # same name (CPACK_INCLUDE_TOPLEVEL_DIRECTORY is on by default for ZIP).
    set(CPACK_PACKAGE_FILE_NAME "${CPACK_PACKAGE_FILE_NAME}-portable")
endif()
