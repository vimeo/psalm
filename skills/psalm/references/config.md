# psalm.xml

Elements and attributes: search `docs/running_psalm/configuration.md` for the name, or `vendor/vimeo/psalm/config.xsd`,
which has all of them.
Changing `psalm.xml` changes what is reported for the whole team: make the change the user asked for, or
propose one and explain it.

## Code Psalm doesn't know

| Element | Effect |
|---|---|
| `<projectFiles>` | analysed: issues are reported here |
| `<projectFiles><ignoreFiles>` | inside the project directories, but not analysed |
| `<extraFiles>` | scanned for classes and functions, reported only where a project file includes or inherits from one |
| Composer `autoload` and `vendor/` | scanned on demand, never reported |

- `UndefinedClass` for code that exists: check the Composer autoloader (`composer dump-autoload`) or add the
  directory to `<extraFiles>`.
- `UnanalyzedCode`: Psalm stopped at the issue reported just before it, or one that is suppressed,
  often a missing dependency. Fix that one and run again: the code that wasn't checked may have issues of its own.
- `MissingExtensionRequirement`: declare `ext-*` in the nearest `composer.json` above the file, in `require`, or in
  `suggest` when the code checks for the extension. Prefer it to `<enableExtensions>`.
- `<stubs><file name="stubs/Legacy.phpstub"/></stubs>`: declarations Psalm should believe over the real code, such as
  a library without types. Stubs don't override classes inside `<projectFiles>`.
- Plugins add framework knowledge. Psalm ships those of PHPUnit, Mockery, Symfony, Laravel, Doctrine and
  webmozart/assert and enables each when the project depends on its library; `--debug` prints `Loaded plugin …`.
  Others: `vendor/bin/psalm-plugin enable <package>`. In a WordPress project where Psalm doesn't know the functions,
  a run of the whole project and `--init` print the commands for `humanmade/psalm-plugin-wordpress`.

## Options worth knowing

- `phpVersion`: the target PHP version, by default from `composer.json`.
- `allowAddBaselineEntries="false"`: the baseline can only shrink.
- `<classesComparedByValue>`: classes whose objects may be compared with `==` (`LooseEqualityComparison`).
- `<forbiddenFunctions>`: functions and methods to report, such as `dd`.
- `maxShapedArraySize`: raise it when a large array shape turns into a generic array. `maxDisjointShapes`: when a check of
  a tag key no longer narrows a union of many shapes.
- `allowInternalNamedArgumentCalls="false"` reports named arguments in calls to `@internal` code, except where a tag such
  as `@arguments-by-name` asks for them.
- Stricter options: [strictness.md](strictness.md). `issueHandlers` and baselines: [fixing.md](fixing.md).
