import TheoreticalCostPage from './TheoreticalCostPage.vue'
import FleetBoardPage from './FleetBoardPage.vue'
import TripsResultPage from './TripsResultPage.vue'

export { TheoreticalCostPage, FleetBoardPage, TripsResultPage }

export const managerialPagesByType = Object.freeze({
  'theoretical-cost-km': TheoreticalCostPage,
  'fleet-board': FleetBoardPage,
  'trips-result': TripsResultPage,
})
