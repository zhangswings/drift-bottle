# 贡献指南 (Contributing)

感谢关注并欢迎贡献代码、压测报告或新语言实现！

## 核心约束：严格兼容 PHP 5.3–8.4

提交任何 `.php` 改动前，请确保满足以下语法规范：

- 使用 `array(...)`，**禁止**短数组 `[...]`
- **禁止**标量参数类型提示与返回值类型声明（如 `function foo(int $x): array`）
- **禁止** `declare(strict_types=1)`、`??` 空合并运算符、`random_int()`、`finally`、`Throwable`
- **禁止** `str_starts_with` / `str_contains`（请用 `strpos`）
- **禁止**已废弃的 `mysql_*` / `ereg*` API，统一使用 `PDO`
- 尽量避免引入第三方 C 扩展依赖（保持零扩展即可部署）

## 本地验证流程

```bash
make lint && make test
```

## 分支与提交建议

- Feature / Fix 请从 `main` 拉出独立分支
- 提 PR 前请确认 GitHub Actions 矩阵（**PHP 5.6 / 7.4 / 8.4**）全部通过
- 如涉及性能优化，请附带前后压测对比命令与环境说明（参照 [docs/BENCHMARK.md](./docs/BENCHMARK.md)）
