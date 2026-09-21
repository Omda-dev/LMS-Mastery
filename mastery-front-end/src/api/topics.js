import { apiRequest } from './http'

const unwrapData = (payload) => payload?.data ?? payload

export const getTopicTaxonomy = async (diplomaId) =>
  unwrapData(await apiRequest(`/api/topics/taxonomy/${diplomaId}`))

export const createTaxonomyItem = async (item) =>
  unwrapData(await apiRequest('/api/topics', { method: 'POST', body: item }))

export const updateTaxonomyItem = async (itemId, changes) =>
  unwrapData(await apiRequest(`/api/topics/${itemId}`, { method: 'PATCH', body: changes }))

export const reorderTaxonomyItems = async (diplomaId, items) =>
  unwrapData(await apiRequest('/api/topics/reorder', {
    method: 'PATCH',
    body: { diploma_node_id: diplomaId, items },
  }))

export const deleteTaxonomyItem = async (itemId) =>
  unwrapData(await apiRequest(`/api/topics/${itemId}`, { method: 'DELETE' }))

export const retireTaxonomyItem = async (itemId) =>
  unwrapData(await apiRequest(`/api/topics/${itemId}/retire`, { method: 'POST' }))

export const reactivateTaxonomyItem = async (itemId) =>
  unwrapData(await apiRequest(`/api/topics/${itemId}/reactivate`, { method: 'POST' }))

export const activateTaxonomyItem = async (itemId) =>
  unwrapData(await apiRequest(`/api/topics/${itemId}/activate`, { method: 'POST' }))
