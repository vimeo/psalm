# Caching

Psalm stores what it parsed and scanned in the *cache directory*. The next run does not parse and scan a file again if the file did not change. Every run still analyses all files, except [with `--diff`](command_line_usage.md).

[`cacheDirectory`](configuration.md#cachedirectory) sets the directory. The default is usually `~/.cache/psalm`, which all projects share:

```text
~/.cache/psalm/
    0123456789abcdef/             # a project, named after a hash of its path
        php-parser/<key>/         # the parsed files
        file_cache/<key>/         # the declarations of each file
        classlike_cache/<key>/    # the classes, interfaces, traits and enums
        file_reference/<key>/     # the references and issues of the last run
        file_results/<key>/       # with --diff, the result of each file
        opcache/                  # the compiled code of Psalm (not on Windows)
        ...                       # other files of Psalm and of plugins
    0123456789abcdef-s/           # the same project, for the language server
```

## What starts a new cache

A change of a PHP file replaces the entries of that file. Other changes start a new, empty `<key>` directory:

| Change | `php-parser` | `file_cache`, `classlike_cache`, `file_results` | `file_reference` |
|---|---|---|---|
| `composer.lock` | kept | new | new |
| the code of a plugin | kept | new | kept |
| `--no-taint-analysis` (or `--taint-analysis`, if the config turns it off) added or removed | kept | new | kept |
| `psalm.xml` (even a comment), `--error-level`, `--php-version` | new | new | new |
| the version of Psalm, the loaded PHP extensions, the [`compressor`](configuration.md#compressor) | new | new | new |

Psalm keeps the old directories for a while. If you switch back to a branch with another `composer.lock`, Psalm finds its cache again.

## What Psalm deletes

Psalm deletes outdated caches at the end of a run:

1. It scans and analyses the files.
2. It prints the report.
3. It deletes the outdated directories, then exits.

| Directory | Deleted when |
|---|---|
| a `<key>` directory | 5 others of the same cache were used after it, or it was not used for 14 days |
| the directory of another project | it was not used for 30 days. **The data plugins store there goes too.** |

Psalm deletes nothing else from the directory of the current project, so `opcache` and the data of plugins stay.

```bash
vendor/bin/psalm                    # deletes
vendor/bin/psalm --timeout=600      # deletes, unless the timeout stops the run
vendor/bin/psalm --read-only-cache  # deletes nothing, and does not count as a use
vendor/bin/psalm --no-cache         # deletes nothing
```

Every run checks the `<key>` directories of its project. Only one run a day checks the other projects.

Deleting takes at most one second, or a tenth of the run time if that is longer. Later runs delete the rest.

To delete the cache yourself:

```bash
vendor/bin/psalm --clear-cache         # deletes the directory of this project
vendor/bin/psalm --clear-global-cache  # deletes the whole cache directory, with all projects
```

## Continuous integration

Save the cache directory after a run and restore it before the next one. `--consolidate-cache` first turns tens of thousands of files into a few:

```bash
# restore the cache directory with your CI's cache step
vendor/bin/psalm                      # analyses, writes each cache entry as a separate file
vendor/bin/psalm --consolidate-cache  # no analysis: merges the entries into an index and a data file per cache
# save the cache directory with your CI's cache step
```

- Consolidate after the last run. A later run writes its entries as separate files again.
- Pass `--consolidate-cache` the same `--error-level`, `--php-version` and `--no-taint-analysis` (or `--taint-analysis`) as the run, because they choose the `<key>` directory.
- With `ext-zstd`, the merged cache is about a third smaller than the separate files.
- Psalm finds the restored cache only if the project is at the same path and none of the changes in the [table above](#what-starts-a-new-cache) happened.

A job that must not change the cache can use `--read-only-cache`:

```bash
vendor/bin/psalm                                    # writes the cache
vendor/bin/psalm --read-only-cache                  # reads it, writes nothing to the cache directory
vendor/bin/psalm --read-only-cache --error-level=3  # has no cache with this error level: scans every file, and says so
```

Plugins then have no directory to write to: `Config::getCacheDirectory()` returns `null`.

## Running without a cache

With `--no-cache` or [`noCache="true"`](configuration.md#nocache), Psalm neither reads nor writes the cache directory.
