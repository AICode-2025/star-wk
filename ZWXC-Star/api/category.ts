/** 分类公开读接口（openapi.yaml）：GET /categories/tree */
import { get, type GetOptions } from '../common/request'
import type { CategoryTreeNode } from '../types/resource'

export function getCategoryTree(options?: GetOptions): Promise<CategoryTreeNode[]> {
	return get<CategoryTreeNode[]>('categories/tree', {}, options)
}
