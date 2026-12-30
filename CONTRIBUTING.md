# Contributing

- `main` has the releases.
- `develop` has the finished work for the next release.
- A release is prepared in a branch with its number, for example `0.1.1`.

## A change

Make a branch from `develop`, run `composer test` and open a pull request against `develop`. GitHub suggests `main`, so change the base.

The engine must not name a class of Magento or Shopware. What only one platform has belongs into its tool.

The tests for what the engine does are in the tools. The CI of a pull request runs them with the changed engine. To run them on your machine, clone [magento-impact-graph](https://github.com/SilinMykola/magento-impact-graph) and [shopware-impact-graph](https://github.com/SilinMykola/shopware-impact-graph) next to this repository, and in each of them:

```bash
composer config repositories.engine '{"type": "path", "url": "../impact-graph-engine", "options": {"versions": {"silin/impact-graph-engine": "0.1.99"}}}'
composer update
composer test
```

Do not commit this change of `composer.json`. `composer config --unset repositories.engine` and `composer update` take it back.

If a tool fails, the change breaks it. Change it so that the tools still work, or release it as the next `0.x` and adapt the tools.

## A release

The tools require `^0.1`: Composer takes every `0.1.x` by itself and never `0.2`. So a change that breaks a tool raises the second number, everything else the third.

1. Make the branch `0.1.1` from `develop` and test it.
2. Merge it into `main` and tag `v0.1.1` there. Packagist takes the tag by itself.
3. Merge `main` into `develop`.
4. A tool that needs the new version raises its requirement.

Use merge commits. A squashed release makes `main` and `develop` drift apart.
