# impact-graph-engine

**This is not a tool of its own.** Install the one for your shop, Composer brings the engine with it:

| Shop | Tool |
|---|---|
| Magento 2, Mage-OS | [`silin/magento-impact-graph`](https://github.com/SilinMykola/magento-impact-graph) |
| Shopware 6 | [`silin/shopware-impact-graph`](https://github.com/SilinMykola/shopware-impact-graph) |

Both show what a change affects and which tests to run. The engine is the part that they have in common: it reads PHP into an index, finds the callers of a method, compares a branch with its base in git, and writes the report as text, Markdown, JSON or an HTML page. It never runs the code of the shop.

What connects code in Magento or in Shopware, for example plugins or decorators, is in the tools. The engine promises nothing to code other than these two tools: any 0.x version can change its classes.

## Develop

```bash
composer install
composer test
```

Most tests of the engine are in the tools, because they run it on a small shop. [CONTRIBUTING.md](https://github.com/SilinMykola/impact-graph-engine/blob/develop/CONTRIBUTING.md) explains how to run them with a changed engine.

## Credits

Created by [Mykola Silin](https://github.com/SilinMykola) together with [Claude](https://claude.com) by Anthropic: the idea, requirements and direction are mine, and most of the code was written by Claude.
